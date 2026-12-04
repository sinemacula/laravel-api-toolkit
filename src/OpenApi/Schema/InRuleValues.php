<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Reads the values of an `in:` rule argument as the validator compares them.
 *
 * The in rule compares string forms, so a value is a number only when its
 * string form matches exactly, while not_in also compares numbers by value.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class InRuleValues
{
    /**
     * Resolve the values of the given type the validator refuses as a list
     * element.
     *
     * A number is refused when numerically equal to a listed one, true as "1",
     * and false or null as an empty string. A numeric string is listed only as
     * written, since its numerically equal forms are endless.
     *
     * @param  string  $argument
     * @param  string|null  $type
     * @return list<bool|float|int|string|null>
     */
    public function forExclusion(string $argument, ?string $type): array
    {
        $values  = $this->parse($argument);
        $numbers = array_filter(array_map($this->number(...), $values), static fn (float|int|null $number): bool => $number !== null);
        $refused = [...$values, ...$numbers];

        if (in_array(1, $numbers, true)) {
            $refused[] = true;
        }

        if (in_array('', $values, true)) {
            array_push($refused, false, null);
        }

        $excluded = [];

        foreach ($refused as $value) {
            if (in_array($value, $excluded, true) || !$this->isOfType($value, $type)) {
                continue;
            }

            $excluded[] = $value;
        }

        return $excluded;
    }

    /**
     * Resolve the enum for a field, using exact numbers on a numeric field.
     *
     * @param  string  $argument
     * @param  string|null  $type
     * @return array<int, float|int|string>
     */
    public function forField(string $argument, ?string $type): array
    {
        $values = $this->parse($argument);

        if (!in_array($type, ['integer', 'number'], true)) {
            return $values;
        }

        return array_map(fn (string $value): float|int|string => $this->exactNumber($value) ?? $value, $values);
    }

    /**
     * Resolve the enum for an array's items, listing any exact number too.
     *
     * @param  string  $argument
     * @return list<float|int|string>
     */
    public function forItems(string $argument): array
    {
        $enum = [];

        foreach ($this->parse($argument) as $value) {
            $enum[] = $value;
            $number = $this->exactNumber($value);

            if ($number === null) {
                continue;
            }

            $enum[] = $number;
        }

        return $enum;
    }

    /**
     * Determine whether a refused value is of the field's JSON type.
     *
     * @param  bool|float|int|string|null  $value
     * @param  string|null  $type
     * @return bool
     */
    private function isOfType(bool|float|int|string|null $value, ?string $type): bool
    {
        return match ($type) {
            'string'            => is_string($value),
            'integer', 'number' => is_int($value) || is_float($value),
            'boolean'           => is_bool($value),
            default             => true,
        };
    }

    /**
     * Split the argument into its values as the validator does.
     *
     * @param  string  $argument
     * @return array<int, string>
     */
    private function parse(string $argument): array
    {
        return array_filter(str_getcsv($argument, escape: '\\'), is_string(...));
    }

    /**
     * Resolve the number whose string form is exactly the given value.
     *
     * @param  string  $value
     * @return float|int|null
     */
    private function exactNumber(string $value): float|int|null
    {
        $number = str_contains($value, '.') ? (float) $value : (int) $value;

        return (string) $number === $value ? $number : null;
    }

    /**
     * Resolve the number a numeric value compares as, as an integer when it
     * renders as one.
     *
     * The validator renders a float to the configured precision before it
     * compares, so a number whose float renders as another value is left out.
     *
     * @param  string  $value
     * @return float|int|null
     */
    private function number(string $value): float|int|null
    {
        if (!is_numeric($value)) {
            return null;
        }

        $number   = $value + 0;
        $float    = (float) $number;
        $rendered = (string) $float;

        return match (true) {
            (float) $rendered !== $float, $this->overflows($value, $number) => null,
            !ctype_digit(ltrim($rendered, '-'))                             => $number,
            !is_int($number) || (int) $rendered === $number                 => (int) $rendered,
            default                                                         => null,
        };
    }

    /**
     * Determine whether an integer value lies beyond the integer range, which
     * the validator then finds equal to no integer.
     *
     * @param  string  $value
     * @param  float|int  $number
     * @return bool
     */
    private function overflows(string $value, float|int $number): bool
    {
        return is_float($number) && preg_match('/^\s*[+-]?\d+\s*$/', $value) === 1;
    }
}
