<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Config\ResourceSettings;
use SineMacula\ApiToolkit\Contracts\ApiResourceInterface;
use SineMacula\ApiToolkit\Exceptions\ResourceMappingException;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;
use SineMacula\ApiToolkit\Http\Resources\Contracts\PreparesBatchedFields;

/**
 * Resolves a polymorphic model to its API resource via the configured map.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PolymorphicResource extends ToolkitResource implements PreparesBatchedFields
{
    /** @var bool Whether to return all fields in the response */
    protected bool $all = false;

    /** @var array<int, string>|null Explicit list of fields to be returned in the response */
    protected ?array $fields = null;

    /** @var array<int, string>|null Explicit list of fields to be excluded from the response */
    protected ?array $excludedFields = null;

    /** @var \SineMacula\ApiToolkit\Contracts\ApiResourceInterface|null The mapped resource, held while its batched fields load */
    private ?ApiResourceInterface $prepared = null;

    /**
     * Force the response to include all available fields.
     *
     * @return self
     */
    public function withAll(): self
    {
        $this->all = true;

        return $this;
    }

    /**
     * Override the default fields and any requested fields.
     *
     * @param  array<int, string>|null  $fields
     * @return self
     */
    public function withFields(?array $fields = null): self
    {
        $this->fields = $fields;

        return $this;
    }

    /**
     * Exclude specific fields from the response.
     *
     * @param  array<int, string>|null  $fields
     * @return self
     */
    public function withoutFields(?array $fields = null): self
    {
        $this->excludedFields = $fields;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>|null
     *
     * @phpstan-ignore method.childReturnType
     */
    #[\Override]
    public function toArray(Request $request): ?array
    {
        $resource = $this->prepared ?? $this->mappedResource();

        if ($resource === null) {
            return null;
        }

        return [
            '_type' => $resource::getResourceType(),
            ...$resource->resolve($request),
        ];
    }

    /**
     * Queue every batched field the mapped resource renders, and keep that
     * resource for the render.
     *
     * @internal
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @return void
     */
    #[\Override]
    public function prepareBatchedFields(BatchPreparation $preparation): void
    {
        $this->prepared = $this->mappedResource();

        if (!$this->prepared instanceof PreparesBatchedFields) {
            return;
        }

        $this->prepared->prepareBatchedFields($preparation);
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
     * Return the resource class the model maps to, or null without a model.
     *
     * @return class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface>|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ResourceMappingException
     */
    public function resourceClass(): ?string
    {
        if (!$this->resource) {
            return null;
        }

        if (!is_object($this->resource)) {
            throw new ResourceMappingException('Resource must be an object to be mapped');
        }

        $class         = $this->resource::class;
        $resourceClass = ResourceSettings::resourceMap()[$class] ?? throw new ResourceMappingException("Resource not found for: {$class}");

        if (!is_subclass_of($resourceClass, ApiResourceInterface::class)) {
            throw new ResourceMappingException("Resource [{$resourceClass}] must implement " . ApiResourceInterface::class);
        }

        return $resourceClass;
    }

    /**
     * Create a new resource collection instance.
     *
     * @param  mixed  $resource
     * @return \SineMacula\ApiToolkit\Http\Resources\PolymorphicCollection
     */
    #[\Override]
    protected static function newCollection(#[\SensitiveParameter] mixed $resource): PolymorphicCollection
    {
        return new PolymorphicCollection($resource, self::class);
    }

    /**
     * Build the mapped resource with this resource's field selection, or null
     * without a model.
     *
     * @return \SineMacula\ApiToolkit\Contracts\ApiResourceInterface|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ResourceMappingException
     */
    private function mappedResource(): ?ApiResourceInterface
    {
        $class = $this->resourceClass();

        if ($class === null) {
            return null;
        }

        $resource = new $class($this->resource, false, $this->fields);

        if ($this->all) {
            $resource->withAll();
        }

        if ($this->excludedFields) {
            $resource->withoutFields($this->excludedFields);
        }

        return $resource;
    }
}
