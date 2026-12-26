<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Schema;

/**
 * How a batched field loads its values.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class BatchLoad
{
    /**
     * Create a new batch load.
     *
     * @param  \Closure(\Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>, \Illuminate\Http\Request|null): iterable<array-key, mixed>  $loader
     * @param  bool  $list
     * @param  int|null  $size
     * @param  mixed  $empty
     */
    public function __construct(

        /** Loads the values of many models, keyed by model key */
        public \Closure $loader,

        /** Whether each value is a list of resources */
        public bool $list = false,

        /** Most models passed to the loader at once, or null when unbounded */
        public ?int $size = null,

        /** What a model without a value renders */
        public mixed $empty = null,
    ) {}
}
