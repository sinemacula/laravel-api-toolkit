<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\VerificationMethod;

/**
 * Fixture user resource whose computed fields declare enum types.
 *
 * `verification` leaves the exporter to generate its example, and the nullable
 * `fallback_verification` and `platform` declare theirs.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class VerifiedUserResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'verified_users';

    /** @var array<int, string> */
    protected static array $default = ['id', 'verification', 'fallback_verification', 'platform'];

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
            Field::compute('verification', static fn ($resource): VerificationMethod => VerificationMethod::SMS)->openapi()->type(VerificationMethod::class)->end(),
            Field::compute('fallback_verification', static fn ($resource): ?VerificationMethod => null)
                ->openapi()->type(VerificationMethod::class)->nullable()->example(null)->end(),
            Field::compute('platform', static fn ($resource): Platform => Platform::MOBILE_APP)->openapi()->type(Platform::class)->nullable()->example('mobile_app')->end(),
        );
    }
}
