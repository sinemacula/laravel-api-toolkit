<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

/**
 * Formats values for the generated guides so a renderer shows them intact.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class Markdown
{
    /** The plain marker shown for an empty value, which no code span can hold. */
    private const string EMPTY = '(empty string)';

    /**
     * Render the value as an inline code span, fenced by a backtick run the
     * value does not contain.
     *
     * @param  string  $value
     * @return string
     */
    public static function code(string $value): string
    {
        if ($value === '') {
            return self::EMPTY;
        }

        $value = self::flatten($value);

        preg_match_all('/`+/', $value, $runs);

        $lengths = array_map(strlen(...), $runs[0]);
        $length  = 1;

        while (in_array($length, $lengths, true)) {
            $length++;
        }

        $fence = str_repeat('`', $length);

        return self::isPadded($value)
            ? $fence . ' ' . $value . ' ' . $fence
            : $fence . $value . $fence;
    }

    /**
     * Escape a table cell so a pipe or line break cannot break the table.
     *
     * @param  string  $text
     * @return string
     */
    public static function cell(string $text): string
    {
        return str_replace('|', '\|', self::flatten($text));
    }

    /**
     * Render the value as a code span inside a table cell.
     *
     * @param  string  $value
     * @return string
     */
    public static function codeCell(string $value): string
    {
        return self::cell(self::code($value));
    }

    /**
     * Determine whether the span needs a space inside each fence, so an edge
     * backtick cannot merge with the fence and an edge space survives the one
     * space a renderer strips from each side.
     *
     * @param  string  $value
     * @return bool
     */
    private static function isPadded(string $value): bool
    {
        if (str_starts_with($value, '`') || str_ends_with($value, '`')) {
            return true;
        }

        return str_starts_with($value, ' ') && str_ends_with($value, ' ') && trim($value, ' ') !== '';
    }

    /**
     * Turn each line ending into a space.
     *
     * @param  string  $text
     * @return string
     */
    private static function flatten(string $text): string
    {
        return str_replace(["\r\n", "\n", "\r"], ' ', $text);
    }
}
