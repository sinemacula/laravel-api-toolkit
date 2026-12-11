<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Enums\CastableTicketChannel;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Enums\TicketPriority;

/**
 * Fixture UUID-keyed ticket model.
 *
 * @property string $id
 * @property string $code
 * @property \Tests\Fixtures\Enums\TicketPriority $priority
 * @property \Tests\Fixtures\Enums\TicketPriority|null $escalation
 * @property \Tests\Fixtures\Enums\TicketPriority|null $urgency
 * @property string|null $triage
 * @property string|null $grade
 * @property \Tests\Fixtures\Enums\DocumentFormat|null $format
 * @property \Illuminate\Support\Stringable|null $channel
 * @property array<string, mixed>|null $meta
 *
 * @method static static create(array<string, mixed> $attributes = [])
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Fillable(['code', 'priority', 'format', 'grade'])]
#[Table('tickets')]
final class Ticket extends Model
{
    use HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'priority'   => TicketPriority::class,
            'escalation' => TicketPriority::class,
            'urgency'    => TicketPriority::class,
            'triage'     => TicketPriority::class,
            'format'     => DocumentFormat::class,
            'channel'    => CastableTicketChannel::class,
            'meta'       => 'array',
        ];
    }

    /**
     * Read the triage column through an accessor, which replaces its cast.
     *
     * @return \Illuminate\Database\Eloquent\Casts\Attribute
     */
    protected function triage(): Attribute
    {
        return Attribute::get(static fn (?string $value): ?string => $value);
    }
}
