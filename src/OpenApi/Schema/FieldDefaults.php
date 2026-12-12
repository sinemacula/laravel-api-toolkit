<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use SineMacula\ApiToolkit\Services\Input\Payload;
use SineMacula\ApiToolkit\Support\PureEnumName;

/**
 * Writes the value a payload property takes when its field is omitted onto the
 * schema translated from the payload's rules.
 *
 * A null default marks a field left unchanged when omitted, so is never
 * written.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class FieldDefaults
{
    /** The message for a default object other than an enum */
    private const string OBJECT_MESSAGE = 'The default of the field [%s] on %s is an object other than an enum, which a request body cannot carry.';

    /**
     * Write each non-null default of a payload onto the optional, permitted
     * property it fills.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  string  $source
     * @return array<array-key, mixed>
     *
     * @throws \LogicException
     */
    public function apply(array $schema, string $source): array
    {
        if (!is_subclass_of($source, Payload::class)) {
            return $schema;
        }

        /** @var list<string> $required */
        $required = $schema['required'] ?? [];

        foreach ($source::defaults() as $key => $default) {

            $property = $schema['properties'][$key] ?? null;

            if ($default === null || !is_array($property) || in_array($key, $required, true)) {
                continue;
            }

            $schema['properties'][$key]['default'] = $this->wireForm($default, $property, $key, $source);
        }

        return $schema;
    }

    /**
     * Return a default as the body would carry it, an empty array as an object
     * where the property admits an object but not a list.
     *
     * @param  mixed  $default
     * @param  array<array-key, mixed>  $property
     * @param  string  $key
     * @param  string  $source
     * @return mixed
     *
     * @throws \LogicException
     */
    private function wireForm(mixed $default, array $property, string $key, string $source): mixed
    {
        $types = (array) ($property['type'] ?? []);

        if ($default === [] && in_array('object', $types, true) && !in_array('array', $types, true)) {
            return new \stdClass;
        }

        return $this->encode($default, $key, $source);
    }

    /**
     * Encode an enum case as its wire value, and each element of an array.
     *
     * @param  mixed  $value
     * @param  string  $key
     * @param  string  $source
     * @return mixed
     *
     * @throws \LogicException
     */
    private function encode(mixed $value, string $key, string $source): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum   => PureEnumName::of($value),
            is_array($value)              => array_map(fn (mixed $item): mixed => $this->encode($item, $key, $source), $value),
            is_object($value)             => throw new \LogicException(sprintf(self::OBJECT_MESSAGE, $key, $source)),
            default                       => $value,
        };
    }
}
