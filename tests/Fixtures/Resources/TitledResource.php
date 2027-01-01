<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\OpenApi\Attributes\Title;
use SineMacula\ApiToolkit\Schema\Field;

/**
 * Fixture for a resource declaring its title.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Title('Account holder')]
final class TitledResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'titled';

    /** @var array<int, string> */
    protected static array $default = ['name'];

    /**
     * Return the resource schema.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public static function schema(): array
    {
        return Field::set(Field::scalar('name'));
    }
}
