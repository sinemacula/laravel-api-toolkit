<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\UserLevel;

/**
 * Fixture user resource whose computed fields declare lists of enum cases.
 *
 * The `platforms` list declares its example, and the `levels` list leaves the
 * exporter to generate one.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ListedUserResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'listed_users';

    /** @var array<int, string> */
    protected static array $default = ['id', 'platforms', 'levels'];

    /**
     * Return the resource schema.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public static function schema(): array
    {
        return Field::set(
            Field::scalar('id'),
            Field::compute('platforms', static fn ($resource): array => [Platform::MOBILE_APP])->openapi()->items(Platform::class)->example(['mobile_app'])->end(),
            Field::compute('levels', static fn ($resource): array => [UserLevel::BRONZE])->openapi()->items(UserLevel::class)->end(),
        );
    }
}
