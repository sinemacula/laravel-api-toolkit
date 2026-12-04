<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Testing\Concerns;

use SineMacula\ApiToolkit\Config\VersioningSettings;

/**
 * Sends a feature test's requests under a chosen API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
trait InteractsWithApiVersions
{
    /**
     * Send the following requests under the given API version.
     *
     * @param  string  $date
     * @return static
     */
    public function withApiVersion(string $date): static
    {
        return $this->withHeader(VersioningSettings::header(), $date);
    }
}
