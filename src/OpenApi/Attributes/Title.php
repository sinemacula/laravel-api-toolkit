<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Set the title of the component schema of a resource, enum or DefinesSchema
 * class.
 *
 * Without one, the title is the component name in separate words.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Title
{
    /**
     * Create a new title.
     *
     * @param  string  $title
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The title of the component schema. */
        public string $title,
    ) {
        if (trim($title) === '') {
            throw new \InvalidArgumentException('A title must not be blank');
        }
    }
}
