<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Support;

use Illuminate\Database\Eloquent\Collection;

/**
 * Records the models each batched loader is called with, and the values it is
 * told to return.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RecordedBatches
{
    /** @var array<string, list<list<array-key>>> The model keys of every call, keyed by field */
    private static array $calls = [];

    /** @var array<string, array<array-key, mixed>> The values each field loads, keyed by model key */
    private static array $values = [];

    /**
     * Forget every call, and set the values to load.
     *
     * @param  array<string, array<array-key, mixed>>  $values
     * @return void
     */
    public static function reset(array $values = []): void
    {
        self::$calls  = [];
        self::$values = $values;
    }

    /**
     * Load a field's values for the models, recording the call.
     *
     * @param  string  $field
     * @param  \Illuminate\Database\Eloquent\Collection<int, covariant \Illuminate\Database\Eloquent\Model>  $models
     * @return array<array-key, mixed>
     */
    public static function load(string $field, Collection $models): array
    {
        /** @var list<array-key> $keys */
        $keys = $models->modelKeys();

        self::$calls[$field][] = $keys;

        return self::$values[$field] ?? [];
    }

    /**
     * Return the model keys of every call made for a field.
     *
     * @param  string  $field
     * @return list<list<array-key>>
     */
    public static function calls(string $field): array
    {
        return self::$calls[$field] ?? [];
    }
}
