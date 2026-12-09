<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\ChangeMigration;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Controllers\TestingController;

/**
 * Fixture change removing the legacy report operations, one by route name and
 * one by controller action, with a description and a migration.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RemoveLegacyReports extends VersionChange
{
    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    #[\Override]
    public function title(): string
    {
        return 'The legacy report operations are removed.';
    }

    /**
     * Describe the change in Markdown.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'Reports are read through the `/reports` endpoint.';
    }

    /**
     * Show the call before and after the change.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ChangeMigration
     */
    #[\Override]
    public function migration(): ChangeMigration
    {
        return new ChangeMigration('`GET /reports/legacy`', '`GET /reports`');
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
