<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Contracts;

/**
 * Contract for a rules source that describes its fields.
 *
 * Each description is exported as the description of the field its rules key
 * names, such as `items.*.sku`, or a container such as `items` or `address`.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface DefinesFieldDescriptions
{
    /**
     * Return the field descriptions keyed by rules key.
     *
     * @return array<array-key, mixed>
     */
    public static function fieldDescriptions(): array;
}
