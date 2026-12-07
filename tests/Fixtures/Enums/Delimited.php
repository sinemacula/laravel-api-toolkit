<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture string-backed enum whose values carry Markdown delimiters.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum Delimited: string
{
    case TICKED  = 'a`b';
    case LEADING = '`a';
    case PIPED   = 'a|b';
    case EMPTY   = '';
}
