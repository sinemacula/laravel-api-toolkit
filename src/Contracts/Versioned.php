<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Contracts;

/**
 * Contract for models that advance their own version on every write.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface Versioned extends HasVersionColumn
{
    /**
     * Advance the version, so the next save writes it even when no column has
     * changed.
     *
     * @return void
     */
    public function markVersionChanged(): void;
}
