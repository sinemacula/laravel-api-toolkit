<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;

/**
 * Fixture second shape describing whatever schema a test sets.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class OtherConfigurableShape implements DefinesSchema
{
    /** @var array<string, mixed> The schema the shape describes */
    public static array $schema = [];

    /**
     * Return the schema the shape describes.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function schema(): array
    {
        return self::$schema;
    }
}
