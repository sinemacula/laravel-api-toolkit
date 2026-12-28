<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Contracts;

/**
 * Contract for models whose stored state carries a version, whatever advances
 * it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface HasVersionColumn
{
    /**
     * Get the name of the column holding the version.
     *
     * @return string
     */
    public function getVersionColumn(): string;
}
