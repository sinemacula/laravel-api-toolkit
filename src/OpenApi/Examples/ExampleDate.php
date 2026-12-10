<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use Carbon\CarbonInterface;
use Illuminate\Support\DateFactory;
use Opis\JsonSchema\Formats\DateTimeFormats;

/**
 * Builds the date a response's date examples are rendered from: 1 January 2025
 * at midnight in the application timezone, created and encoded the way the
 * application creates and encodes dates.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ExampleDate
{
    /**
     * Create the example date through the application's date factory.
     *
     * @return \Carbon\CarbonInterface
     */
    public static function date(): CarbonInterface
    {
        return (new DateFactory)->parse('2025-01-01 00:00:00');
    }

    /**
     * Encode the example date as a JSON response does, else as ISO 8601 when
     * that encoding is not an RFC 3339 date-time.
     *
     * @return string
     */
    public static function json(): string
    {
        $date = self::date();
        $json = $date->jsonSerialize();

        return is_string($json) && DateTimeFormats::dateTime($json) ? $json : $date->toIso8601String();
    }
}
