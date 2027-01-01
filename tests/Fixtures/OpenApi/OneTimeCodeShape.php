<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Attributes\Title;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;

/**
 * Fixture for a shape titled by its attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Title('One-time passcode')]
final class OneTimeCodeShape implements DefinesSchema
{
    /**
     * Return the schema of the shape.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function schema(): array
    {
        return ['type' => 'object'];
    }
}
