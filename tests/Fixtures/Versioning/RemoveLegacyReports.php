<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Controllers\TestingController;

/**
 * Fixture change removing the legacy report operations, one by route name and
 * one by controller action.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RemoveLegacyReports extends VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'The legacy report operations are removed.';
    }

    /**
     * List the operations the change removes.
     *
     * @return list<string>
     */
    #[\Override]
    public function removesOperations(): array
    {
        return ['reports.legacy', TestingController::class . '@legacy'];
    }
}
