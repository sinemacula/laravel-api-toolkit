<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Enumerable;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;
use SineMacula\ApiToolkit\Http\Resources\Contracts\PreparesBatchedFields;

/**
 * Resource collection that applies the requested field selection to each item.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ApiResourceCollection extends ToolkitCollection implements PreparesBatchedFields
{
    /** @var array<int, string>|null Explicit list of fields to be returned in the collection */
    protected ?array $fields;

    /** @var array<int, string>|null Explicit list of fields to be excluded in the response */
    protected ?array $excludedFields;

    /** @var array{string, array<int, string>}|null The pivot accessor and the columns each item renders from it */
    private ?array $pivot = null;

    /** @var bool Whether the resource rendering this collection prepared its items */
    private bool $prepared = false;

    /**
     * Transform the resource collection into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<int|string, array<string, mixed>>
     */
    #[\Override]
    public function toArray(Request $request): array
    {
        return $this->prepared
            ? array_map(static fn (ApiResource $item): array => $item->resolve($request), $this->items())
            : BatchPreparation::resolve($this->selectedItems(), $request);
    }

    /**
     * Queue every batched field below this collection, and keep what each item
     * settles for the render.
     *
     * @internal
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @return void
     */
    #[\Override]
    public function prepareBatchedFields(BatchPreparation $preparation): void
    {
        foreach ($this->selectedItems() as $item) {
            $item->prepareBatchedFields($preparation);
        }

        $this->prepared = true;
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
        $this->prepared = false;
    }

    /**
     * Override the default and requested fields with the given set.
     *
     * @param  array<int, string>|null  $fields
     * @return self
     */
    public function withFields(?array $fields = null): self
    {
        $this->fields = $fields;
        $this->releaseBatchedFields();

        return $this;
    }

    /**
     * Remove the given fields from the response.
     *
     * @param  array<int, string>|null  $fields
     * @return self
     */
    public function withoutFields(?array $fields = null): self
    {
        $this->excludedFields = $fields;
        $this->releaseBatchedFields();

        return $this;
    }

    /**
     * Render the given columns of each item's pivot loaded under the accessor.
     *
     * Mutates this collection, as withFields() does.
     *
     * @param  string  $accessor
     * @param  array<int, string>  $columns
     * @return self
     */
    public function withPivot(string $accessor, array $columns): self
    {
        $this->pivot = [$accessor, $columns];
        $this->releaseBatchedFields();

        return $this;
    }

    /**
     * Wrap each item in the collected resource by its value alone.
     *
     * The framework passes each item's key as the second constructor argument,
     * which a resource reads as its load-missing flag, so every item after the
     * first would load the relations its planner deliberately left unloaded.
     *
     * @param  mixed  $resource
     * @return mixed
     */
    #[\Override]
    protected function collectResource(mixed $resource): mixed
    {
        $collects = $this->collects;
        $wrap     = static fn (mixed $item): mixed => $item instanceof $collects ? $item : new $collects($item);

        return parent::collectResource(match (true) {
            $resource instanceof AbstractPaginator, $resource instanceof AbstractCursorPaginator => $resource->through($wrap),
            $resource instanceof Enumerable                                                      => $resource->collect()->map($wrap),
            is_array($resource)                                                                  => array_map($wrap, $resource),
            default                                                                              => $resource,
        });
    }

    /**
     * Return the collected resources.
     *
     * @return array<int|string, \SineMacula\ApiToolkit\Http\Resources\ApiResource>
     */
    private function items(): array
    {
        /** @var array<int|string, \SineMacula\ApiToolkit\Http\Resources\ApiResource> */
        return collect($this->collection)->all();
    }

    /**
     * Apply this collection's field selection and pivot to each item.
     *
     * @return array<int|string, \SineMacula\ApiToolkit\Http\Resources\ApiResource>
     */
    private function selectedItems(): array
    {
        $items = $this->items();

        foreach ($items as $item) {

            if (isset($this->fields)) {
                $item->withFields($this->fields);
            }

            if (isset($this->excludedFields)) {
                $item->withoutFields($this->excludedFields);
            }

            if ($this->pivot === null) {
                continue;
            }

            $item->withPivot(...$this->pivot);
        }

        return $items;
    }
}
