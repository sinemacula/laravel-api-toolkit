<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Schema;

/**
 * Field schema helper for values loaded for many models in one call.
 *
 * @phpstan-type ModelCollection \Illuminate\Database\Eloquent\Collection<int, covariant \Illuminate\Database\Eloquent\Model>
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class BatchField extends BaseDefinition
{
    /** @var class-string<\SineMacula\ApiToolkit\Http\Resources\ApiResource>|null The resource each value renders through */
    private ?string $resource = null;

    /** @var bool Whether each model's value is a list */
    private bool $list = false;

    /** @var int|null Most models passed to the loader at once */
    private ?int $size = null;

    /** @var array{mixed}|null The declared empty value, or null when undeclared */
    private ?array $empty = null;

    /**
     * Prevent direct instantiation.
     *
     * @param  string  $name
     * @param  \Closure(ModelCollection, \Illuminate\Http\Request|null): iterable<array-key, mixed>  $loader
     * @param  string|null  $alias
     */
    private function __construct(

        /** The field's canonical name */
        private readonly string $name,

        /** Loads the values of many models, keyed by model key */
        private readonly \Closure $loader,

        /** Optional alias to expose this field under */
        private readonly ?string $alias,
    ) {}

    /**
     * Define a field whose values the loader returns for many models at once.
     *
     * The loader receives distinct models of one class, and keys each value by
     * its model's getKey().
     *
     * @param  string  $field
     * @param  callable(ModelCollection, \Illuminate\Http\Request|null): iterable<array-key, mixed>  $loader
     * @param  string|null  $alias
     * @return self
     */
    public static function of(string $field, callable $loader, ?string $alias = null): self
    {
        return new self($field, $loader(...), $alias);
    }

    /**
     * Render each value through a resource.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Http\Resources\ApiResource>  $resource
     * @return self
     */
    public function resource(string $resource): self
    {
        $this->resource = $resource;
        $this->list     = false;

        return $this;
    }

    /**
     * Render each value as a list of resources.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Http\Resources\ApiResource>  $resource
     * @return self
     */
    public function listOf(string $resource): self
    {
        $this->resource = $resource;
        $this->list     = true;

        return $this;
    }

    /**
     * Bound the models passed to the loader in one call.
     *
     * @param  int  $size
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public function batchSize(int $size): self
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('A batch size must be at least 1');
        }

        $this->size = $size;

        return $this;
    }

    /**
     * Set what a model without a value renders, in place of null or, for a
     * list, an empty list.
     *
     * @param  mixed  $value
     * @return self
     */
    public function emptyAs(mixed $value): self
    {
        $this->empty = [$value];

        return $this;
    }

    /**
     * Convert this definition to a normalized array.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public function toArray(): array
    {
        $empty = $this->list ? [] : null;

        if ($this->empty !== null) {
            [$empty] = $this->empty;
        }

        return [
            $this->alias ?? $this->name => array_filter([
                'batch'    => new BatchLoad($this->loader, $this->list, $this->size, $empty),
                'resource' => $this->resource,
                'extras'   => $this->extras ?: null,
                'needs'    => $this->needs ?: null,
                ...$this->commonAttributes(),
            ], static fn (mixed $value): bool => $value !== null),
        ];
    }
}
