<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Attributes;

/**
 * Declare the Eloquent model an API resource presents.
 *
 * Repeatable. A model has one canonical resource, which its relations and
 * polymorphic lookups use; an explicit resource_map entry always wins over it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class ForModel
{
    /**
     * Create a new resource model binding.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     * @param  bool  $canonical
     */
    public function __construct(

        /** The model class this resource presents */
        public string $model,

        /** Whether this is the model's own resource, not an additional one */
        public bool $canonical = true,
    ) {}
}
