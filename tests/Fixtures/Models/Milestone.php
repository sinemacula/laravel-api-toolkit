<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Fixture milestone model holding a date and a date-time cast, tagged through a
 * pivot that casts its tagging time.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $due_on
 * @property \Illuminate\Support\Carbon $reached_at
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Table('milestones')]
#[Unguarded]
final class Milestone extends Model
{
    /**
     * Get the tags of the milestone.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\Tests\Fixtures\Models\Tag, $this, \Tests\Fixtures\Models\MilestoneTag>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(MilestoneTag::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'due_on'     => 'date',
            'reached_at' => 'datetime',
        ];
    }
}
