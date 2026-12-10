<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Describe an enum's component schema, or one of its cases, in Markdown.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_CLASS_CONSTANT)]
final readonly class Description
{
    /**
     * Create a new description.
     *
     * @param  string  $description
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The Markdown description of the enum or case. */
        public string $description,
    ) {
        if (trim($description) === '') {
            throw new \InvalidArgumentException('A description must not be blank');
        }
    }
}
