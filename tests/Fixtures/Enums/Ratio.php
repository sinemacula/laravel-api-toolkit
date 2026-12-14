<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture string-backed enum with a fractional and a zero-padded numeric value.
 *
 * Proves a numeric enum field documents a value only when it is written
 * canonically.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum Ratio: string
{
    case HALF   = '0.5';
    case PADDED = '05';
}
