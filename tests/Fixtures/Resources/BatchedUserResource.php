<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\BatchField;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\ApiToolkit\Schema\Relation;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Support\RecordedBatches;

/**
 * Fixture user resource whose values load in batches, embedding posts that load
 * theirs.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class BatchedUserResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'batched_users';

    /** @var array<int, string> */
    protected static array $default = ['id', 'name'];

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
            Field::scalar('name'),
            BatchField::of('presence', static fn (Collection $users): array => RecordedBatches::load('presence', $users))
                ->resource(PresenceResource::class)
                ->needs('id'),
            BatchField::of('sessions', static fn (Collection $users): array => RecordedBatches::load('sessions', $users))
                ->listOf(PresenceResource::class)
                ->batchSize(2),
            BatchField::of('score', static fn (Collection $users): array => RecordedBatches::load('score', $users), 'rating')
                ->transform(static fn (ApiResource $resource, mixed $value): mixed => is_int($value) ? $value * 10 : null)
                ->emptyAs(0),
            BatchField::of('secret', static fn (Collection $users): array => RecordedBatches::load('secret', $users))
                ->guard(static fn (ApiResource $resource): bool => $resource->resource instanceof User && $resource->resource->name !== 'Bob')
                ->visibleTo(static fn (?Request $request): bool => $request?->query('hide') === null),
            Relation::to('posts', BatchedPostResource::class)->limit(2),
        );
    }
}
