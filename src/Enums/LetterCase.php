<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Enums;

/**
 * Defines the letter case a name takes.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum LetterCase: string
{
    /** Every letter in lower case */
    case LOWER = 'lower';

    /** Every letter in upper case */
    case UPPER = 'upper';

    /**
     * Put every letter of the name in this case.
     *
     * @param  string  $name
     * @return string
     */
    public function apply(string $name): string
    {
        return match ($this) {
            self::LOWER => strtolower($name),
            self::UPPER => strtoupper($name),
        };
    }
}
