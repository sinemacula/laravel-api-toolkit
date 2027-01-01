<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\Schema\BatchLoad;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;

/**
 * Describes the batched fields that render through a resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class BatchedFieldSchemaBuilder
{
    /**
     * List each resource to document with its model: every registered resource,
     * then those only a batched field renders.
     *
     * A batched value need not be a model, so its fields are described by their
     * declarations alone.
     *
     * @param  array<class-string, non-empty-list<class-string>>  $resourceModels
     * @return list<array{class-string, class-string}>
     */
    public function documented(array $resourceModels): array
    {
        $registered = [];
        $batched    = [];

        foreach ($resourceModels as $resourceClass => $modelClasses) {

            $registered[$resourceClass] = [$resourceClass, $modelClasses[0]];

            foreach (SchemaCompiler::compile($resourceClass)->getFields() as $field) {

                if ($field->batch === null || $field->resource === null || !class_exists($field->resource)) {
                    continue;
                }

                $batched[$field->resource] = [$field->resource, \stdClass::class];
            }
        }

        return array_values($registered + $batched);
    }

    /**
     * Build a field's property: a reference to its resource, or a list of them,
     * with its empty value unless an empty list already covers it.
     *
     * @param  \SineMacula\ApiToolkit\Schema\BatchLoad  $load
     * @param  string  $resource
     * @return array<string, mixed>
     */
    public function build(BatchLoad $load, string $resource): array
    {
        /** @var class-string $resource */
        $target = ['$ref' => ResourceSchemaBuilder::SCHEMA_REF_PREFIX . SchemaComponentName::fromResource($resource)];
        $value  = $load->list ? ['type' => 'array', 'items' => $target] : $target;

        if ($load->list && $load->empty === []) {
            return $value;
        }

        // oneOf would refuse an empty value that also matches the resource
        return $load->empty === null
            ? ['oneOf' => [$value, ['type' => 'null']]]
            : ['anyOf' => [$value, ['const' => $load->empty]]];
    }
}
