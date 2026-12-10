<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Naming;

/**
 * Derives a sentence case title from a component schema name.
 *
 * Words are split at separators and case boundaries; an acronym keeps its
 * capitals, so "HTTPStatus" is titled "HTTP status".
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SchemaTitle
{
    /** The separators and case boundaries between words, keeping a run of capitals whole */
    private const string WORD_BOUNDARY = '/[\s._-]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/';

    /** A word of two or more capitals and no lowercase letter */
    private const string ACRONYM = '/^(?=(?:[^A-Z]*[A-Z]){2})[^a-z]+$/';

    /**
     * Derive the title of the given component schema name.
     *
     * @param  string  $name
     * @return string
     */
    public static function fromName(string $name): string
    {
        $words = array_map(
            static fn (string $word): string => preg_match(self::ACRONYM, $word) === 1 ? $word : strtolower($word),
            preg_split(self::WORD_BOUNDARY, $name, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        );

        return ucfirst(implode(' ', $words));
    }
}
