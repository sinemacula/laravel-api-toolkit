<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change renaming the user's name field.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RenameUserName extends VersionChange
{
    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    #[\Override]
    public function title(): string
    {
        return 'The user name field is renamed to full_name.';
    }
}
