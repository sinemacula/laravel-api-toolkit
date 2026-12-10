<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change no longer sending the user renamed webhook.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class StopUserRenamedWebhook extends VersionChange
{
    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    #[\Override]
    public function title(): string
    {
        return 'The user renamed webhook is no longer sent.';
    }

    /**
     * List the operations the change removes.
     *
     * @return list<string>
     */
    #[\Override]
    public function removesOperations(): array
    {
        return ['user.renamed'];
    }
}
