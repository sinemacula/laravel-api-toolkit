<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Naming;

use SineMacula\ApiToolkit\OpenApi\Attributes\Title;

/**
 * Derives a component schema's title from its name: sentence case for an enum,
 * title case for any other schema.
 *
 * Words are split at separators and case boundaries; an acronym keeps its
 * capitals, so "HTTPStatus" is titled "HTTP status" or "HTTP Status".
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
     * Derive the sentence case title of the given component schema name.
     *
     * @param  string  $name
     * @return string
     */
    public static function inSentenceCase(string $name): string
    {
        return ucfirst(implode(' ', self::words($name)));
    }

    /**
     * Derive the title case title of the given component schema name.
     *
     * @param  string  $name
     * @return string
     */
    public static function inTitleCase(string $name): string
    {
        return implode(' ', array_map(ucfirst(...), self::words($name)));
    }

    /**
     * Read the title a resource or DefinesSchema class declares, else its
     * component schema name in title case.
     *
     * @param  class-string  $class
     * @param  string  $name
     * @return string
     */
    public static function ofClass(string $class, string $name): string
    {
        $attributes = class_exists($class) ? (new \ReflectionClass($class))->getAttributes(Title::class) : [];

        return $attributes === [] ? self::inTitleCase($name) : $attributes[0]->newInstance()->title;
    }

    /**
     * Split a name into lowercase words, acronyms kept whole.
     *
     * @param  string  $name
     * @return list<string>
     */
    private static function words(string $name): array
    {
        return array_map(
            static fn (string $word): string => preg_match(self::ACRONYM, $word) === 1 ? $word : strtolower($word),
            preg_split(self::WORD_BOUNDARY, $name, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        );
    }
}
