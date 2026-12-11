<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;
use Tests\Fixtures\Enums\TicketPriority;
use Tests\Fixtures\Enums\UserStatus;

/**
 * Fixture ticket resource declaring enum types on the columns a route can key
 * on.
 *
 * `grade` is uncast and `priority` cast to another enum, each emitting its
 * column. `escalation` transforms its column, `urgency` computes its value and
 * `triage` is read through a model accessor, so none can use its declaration.
 * `format` is cast to a pure enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class GradedTicketResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'graded_tickets';

    /** @var array<int, string> */
    protected static array $default = ['id', 'grade'];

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
            Field::scalar('grade')->openapi()->type(TicketPriority::class)->nullable()->description('How urgent the ticket is.')->end(),
            Field::scalar('priority')->openapi()->type(UserStatus::class)->end(),
            Field::scalar('escalation')
                ->transform(static fn ($resource, mixed $value): mixed => $value)
                ->openapi()->type(UserStatus::class)->end(),
            Field::compute('urgency', static fn ($resource): UserStatus => UserStatus::ACTIVE)->openapi()->type(UserStatus::class)->end(),
            Field::scalar('triage')->openapi()->type(UserStatus::class)->end(),
            Field::scalar('format')->openapi()->type(UserStatus::class)->end(),
        );
    }
}
