<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs\Enums;

/**
 * The reference guides api-toolkit:docs:generate can write, each backed by its
 * setting value.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum GeneratedGuide: string
{
    /** The error catalogue, written to the docs root */
    case ERROR_CATALOGUE = 'error_catalogue';

    /** The enum reference, written to the docs root */
    case ENUM_REFERENCE = 'enum_reference';

    /** The query surface reference, written per audience */
    case QUERY_SURFACE = 'query_surface';

    /**
     * Return the filename the guide is written to.
     *
     * @return string
     */
    public function file(): string
    {
        return match ($this) {
            self::ERROR_CATALOGUE => '40-error-catalogue.md',
            self::ENUM_REFERENCE  => '50-enum-reference.md',
            self::QUERY_SURFACE   => '60-query-surface-reference.md',
        };
    }
}
