<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use SineMacula\ApiToolkit\Contracts\HasVersionColumn;

/**
 * Fixture model whose version something else advances.
 *
 * @property int $id
 * @property string $title
 * @property int $version
 *
 * @method static static create(array<string, mixed> $attributes = [])
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @phpstan-ignore sineMaculaLaravel.modelBehaviour
 */
#[Fillable(['title'])]
#[Table('documents')]
final class ReplicatedDocument extends Model implements HasVersionColumn
{
    /**
     * Get the name of the column holding the version.
     *
     * @return string
     */
    #[\Override]
    public function getVersionColumn(): string
    {
        return 'version';
    }

    /**
     * Get the document's tags.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\Tests\Fixtures\Models\Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'document_tag', 'document_id');
    }
}
