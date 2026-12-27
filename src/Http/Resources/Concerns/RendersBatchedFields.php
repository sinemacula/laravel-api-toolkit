<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources\Concerns;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\MissingValue;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchReach;
use SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields;
use SineMacula\ApiToolkit\Http\Resources\Contracts\PreparesBatchedFields;
use SineMacula\ApiToolkit\Schema\BatchLoad;
use SineMacula\ApiToolkit\Schema\CompiledFieldDefinition;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Support\PureEnumName;

/**
 * Settles a resource's batched fields, and the relations that lead to others,
 * before it renders.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @phpstan-require-extends \SineMacula\ApiToolkit\Http\Resources\ApiResource
 */
trait RendersBatchedFields
{
    /** @var \SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields|null The values settled for this resource by the one that renders it */
    private ?PreparedFields $prepared = null;

    /**
     * Resolve export rows together, so each batched field loads once per chunk.
     *
     * The exporter calls it on a resource that implements its
     * ResolvesExportRowsInBatches contract.
     *
     * @param  non-empty-list<static>  $resources
     * @param  \Illuminate\Http\Request  $request
     * @return list<array<array-key, mixed>>
     */
    public static function resolveExportRows(array $resources, Request $request): array
    {
        return array_values(BatchPreparation::resolve($resources, $request));
    }

    /**
     * Queue every batched field below this resource, and keep what it settles
     * for the render.
     *
     * @internal
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @return void
     */
    #[\Override]
    public function prepareBatchedFields(BatchPreparation $preparation): void
    {
        $this->prepared = BatchReach::reaches(static::class) ? $this->settleFields($preparation) : null;
    }

    /**
     * Drop what was prepared, so the next render prepares afresh.
     *
     * @internal
     *
     * @return void
     */
    #[\Override]
    public function releaseBatchedFields(): void
    {
        $this->prepared = null;
    }

    /**
     * Prepare a resource nothing prepared, or return null when it renders no
     * batched field.
     *
     * @param  \Illuminate\Http\Request|null  $request
     * @return \SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields|null
     */
    private function prepareAlone(?Request $request): ?PreparedFields
    {
        if (!BatchReach::reaches(static::class)) {
            return null;
        }

        $preparation = new BatchPreparation($request);
        $prepared    = $this->settleFields($preparation);

        $preparation->load();

        return $prepared;
    }

    /**
     * Settle the selected relations that reach a batched field, and queue the
     * selected batched fields.
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @return \SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields
     */
    private function settleFields(BatchPreparation $preparation): PreparedFields
    {
        $schema   = SchemaCompiler::compile(static::class);
        $prepared = new PreparedFields;

        foreach ($this->fieldResolver->getFields(static::class) as $field) {

            $definition = $schema->getField($field);

            if ($definition?->batch !== null) {
                $this->queueBatchedField($preparation, $prepared, $field, $definition, $definition->batch);
            }

            if ($definition === null || !BatchReach::isReachedThrough($definition)) {
                continue;
            }

            $value = $this->valueResolver->resolveFieldValue($field, $definition, $this, $preparation->request);

            $prepared->hold($field, $value, $this->valueResolver->wasTruncated());

            if (!$value instanceof PreparesBatchedFields) {
                continue;
            }

            $value->prepareBatchedFields($preparation);
        }

        return $prepared;
    }

    /**
     * Queue a batched field, held as missing until its value loads.
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields  $prepared
     * @param  string  $field
     * @param  \SineMacula\ApiToolkit\Schema\CompiledFieldDefinition  $definition
     * @param  \SineMacula\ApiToolkit\Schema\BatchLoad  $load
     * @return void
     */
    private function queueBatchedField(BatchPreparation $preparation, PreparedFields $prepared, string $field, CompiledFieldDefinition $definition, BatchLoad $load): void
    {
        $prepared->hold($field, new MissingValue);

        $guards = new GuardEvaluator;

        if (
            !is_object($this->resource)
            || !$guards->passesCallerGuards($definition->callerGuards, $preparation->request)
            || !$guards->passesGuards($definition->guards, $this, $preparation->request)
        ) {
            return;
        }

        $preparation->queue($this, $field, $load, $this->resource, function (mixed $loaded) use ($prepared, $field, $definition, $load): void {
            $prepared->hold($field, $this->presentBatchedValue($definition, $load, $loaded));
        });
    }

    /**
     * Turn the value a batch loaded into the one the field renders.
     *
     * The transformers read the loaded value, before a child resource wraps it.
     * No value, or one transformed to null, renders the empty value.
     *
     * @param  \SineMacula\ApiToolkit\Schema\CompiledFieldDefinition  $definition
     * @param  \SineMacula\ApiToolkit\Schema\BatchLoad  $load
     * @param  mixed  $value
     * @return mixed
     */
    private function presentBatchedValue(CompiledFieldDefinition $definition, BatchLoad $load, mixed $value): mixed
    {
        foreach ($definition->transformers as $transformer) {
            $value = $value === null ? null : $transformer($this, $value);
        }

        /** @var class-string<\SineMacula\ApiToolkit\Http\Resources\ApiResource>|null $resource */
        $resource = $definition->resource;

        return match (true) {
            $value    === null => $load->empty,
            $resource === null => PureEnumName::encode($value),
            $load->list        => $resource::collection(collect(is_iterable($value) ? $value : [$value])->values()),
            default            => new $resource($value),
        };
    }
}
