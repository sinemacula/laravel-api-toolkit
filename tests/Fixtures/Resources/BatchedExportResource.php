<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Collection;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\Concerns\DerivesTabularSchema;
use SineMacula\ApiToolkit\Schema\BatchField;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\Exporter\Contracts\ProvidesTabularExport;
use SineMacula\Exporter\Contracts\ResolvesExportRowsInBatches;
use Tests\Fixtures\Support\RecordedBatches;

/**
 * Fixture resource that exports a batched field.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class BatchedExportResource extends ApiResource implements ProvidesTabularExport, ResolvesExportRowsInBatches
{
    use DerivesTabularSchema;

    /** @var string */
    public const string RESOURCE_TYPE = 'batched_exports';

    /** @var array<int, string> */
    protected static array $default = ['name', 'score'];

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
            BatchField::of('score', static fn (Collection $users): array => RecordedBatches::load('score', $users)),
        );
    }
}
