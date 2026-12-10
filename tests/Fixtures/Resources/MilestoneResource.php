<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\ApiToolkit\Schema\Max;
use SineMacula\ApiToolkit\Schema\Relation;

/**
 * Fixture milestone resource rendering a date in each way a response can: a
 * cast read straight, a date helper, a pivot column and an aggregate.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class MilestoneResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'milestones';

    /** @var array<int, string> */
    protected static array $default = ['id', 'created_at', 'updated_on', 'tags', 'aggregates'];

    /** @var array<int, string> */
    protected static array $fixed = ['due_on', 'reached_at'];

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
            Field::scalar('due_on'),
            Field::scalar('reached_at'),
            Field::timestamp('created_at'),
            Field::date('updated_at', 'updated_on'),
            Relation::to('tags', TagResource::class)->pivot('tagged_at'),
            Max::of('tags', 'created_at', 'last_tagged_at')->default(),
        );
    }
}
