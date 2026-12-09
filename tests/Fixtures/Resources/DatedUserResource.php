<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;

/**
 * Fixture user resource rendering its timestamps through the date helpers:
 * plainly, transformed, declaring another format and declaring an enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DatedUserResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'dated_users';

    /** @var array<int, string> */
    protected static array $default = ['id'];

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
            Field::timestamp('created_at'),
            Field::date('updated_at', 'updated_on'),
            Field::timestamp('created_at', 'created_label')->transform(static fn ($resource, mixed $value): mixed => $value),
            Field::timestamp('updated_at', 'updated_day')->openapi()->format('date')->end(),
            Field::timestamp('updated_at', 'released_at')->openapi()->enum(['2026-01-01T00:00:00+00:00'])->end(),
        );
    }
}
