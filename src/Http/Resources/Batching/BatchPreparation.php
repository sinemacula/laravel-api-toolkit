<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources\Batching;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\Contracts\PreparesBatchedFields;
use SineMacula\ApiToolkit\Schema\BatchLoad;

/**
 * Queues the batched fields of everything one outermost resource renders, then
 * loads each field's values together.
 *
 * Laravel resolves nested resources one at a time while encoding, so nothing
 * could batch across them without this pass.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class BatchPreparation
{
    /** @var array<string, array{load: \SineMacula\ApiToolkit\Schema\BatchLoad, models: array<array-key, \Illuminate\Database\Eloquent\Model>, receivers: list<array{array-key, \Closure(mixed): void}>}> Queued loads, keyed by field, model class and connection */
    private array $groups = [];

    /**
     * Create a new batch preparation.
     *
     * @param  \Illuminate\Http\Request|null  $request
     */
    public function __construct(

        /** The request the resources render for */
        public readonly ?Request $request,
    ) {}

    /**
     * Resolve resources that share their batched loads, preserving their keys.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, \Illuminate\Http\Resources\Json\JsonResource&\SineMacula\ApiToolkit\Http\Resources\Contracts\PreparesBatchedFields>  $resources
     * @param  \Illuminate\Http\Request  $request
     * @return array<TKey, array<array-key, mixed>>
     */
    public static function resolve(array $resources, Request $request): array
    {
        $preparation = new self($request);

        try {
            foreach ($resources as $resource) {
                $resource->prepareBatchedFields($preparation);
            }

            $preparation->load();

            return array_map(static fn (PreparesBatchedFields $resource): array => $resource->resolve($request), $resources);
        } finally {
            foreach ($resources as $resource) {
                $resource->releaseBatchedFields();
            }
        }
    }

    /**
     * Queue a model for a batched field, handing its raw value to the receiver
     * once loaded, or null when the loader returns none.
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\ApiResource  $resource
     * @param  string  $field
     * @param  \SineMacula\ApiToolkit\Schema\BatchLoad  $load
     * @param  object  $model
     * @param  \Closure(mixed): void  $receiver
     * @return void
     *
     * @throws \LogicException
     */
    public function queue(ApiResource $resource, string $field, BatchLoad $load, object $model, \Closure $receiver): void
    {
        $key = $model instanceof Model ? $model->getKey() : null;

        if (!$model instanceof Model || (!is_int($key) && !is_string($key))) {
            throw new \LogicException(sprintf('Batched field "%s" of %s needs a model with an integer or string key.', $field, $resource::class));
        }

        $group = implode('|', [$resource::class, $field, $model::class, $model->getConnectionName()]);

        $this->groups[$group]                 ??= ['load' => $load, 'models' => [], 'receivers' => []];
        $this->groups[$group]['models'][$key] ??= $model;
        $this->groups[$group]['receivers'][] = [$key, $receiver];
    }

    /**
     * Load every queued field and hand each value to its receiver.
     *
     * @return void
     */
    public function load(): void
    {
        foreach ($this->groups as ['load' => $load, 'models' => $models, 'receivers' => $receivers]) {

            $values = [];

            foreach (array_chunk($models, max($load->size ?? count($models), 1), true) as $batch) {
                $loaded = iterator_to_array(($load->loader)(reset($batch)->newCollection(array_values($batch)), $this->request));
                $values += array_intersect_key($loaded, $batch);
            }

            foreach ($receivers as [$key, $receiver]) {
                $receiver($values[$key] ?? null);
            }
        }

        $this->groups = [];
    }
}
