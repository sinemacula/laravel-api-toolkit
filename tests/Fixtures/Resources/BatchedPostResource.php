<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Collection;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\BatchField;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\ApiToolkit\Schema\Relation;
use Tests\Fixtures\Support\RecordedBatches;

/**
 * Fixture post resource with a batched field, embedding its batched author.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class BatchedPostResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'batched_posts';

    /** @var array<int, string> */
    protected static array $default = ['id', 'title'];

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
            Field::scalar('title'),
            BatchField::of('views', static fn (Collection $posts): array => RecordedBatches::load('views', $posts)),
            Relation::to('user', BatchedUserResource::class),
        );
    }
}
