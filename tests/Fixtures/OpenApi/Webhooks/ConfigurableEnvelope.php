<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;

/**
 * Describes whatever envelope schema a test sets.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ConfigurableEnvelope implements DefinesSchema
{
    /** @var array<string, mixed> The schema the envelope describes */
    public static array $schema = [];

    /**
     * Return the schema the envelope describes.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function schema(): array
    {
        return self::$schema;
    }
}
