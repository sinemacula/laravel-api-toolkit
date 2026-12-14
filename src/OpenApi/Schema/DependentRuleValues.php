<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Reads which values of another field satisfy the value list of a dependent
 * rule, such as `required_if`, or its acceptance, such as
 * `required_if_accepted`, as the validator compares them.
 *
 * The validator compares loosely unless the other value is a boolean or null,
 * reads `true` and `false` as booleans when the other field is a boolean, and
 * `null` in any case as null when the other value is null or absent. It
 * compares acceptance strictly, and never matches an absent value.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DependentRuleValues
{
    /** The values the accepted and declined rules admit */
    public const array ACCEPTANCE_VALUES = [
        'accepted' => ['yes', 'on', '1', 1, true, 'true'],
        'declined' => ['no', 'off', '0', 0, false, 'false'],
    ];

    /** The JSON types a field of no documented type may hold */
    private const array ANY_TYPE = ['string', 'number', 'boolean', 'null'];

    /** The values the boolean rule accepts */
    private const array BOOLEAN_VALUES = [true, false, 0, 1, '0', '1'];

    /** The magnitude below which a float holds an exact integer */
    private const int EXACT_INTEGER_LIMIT = 2 ** 53;

    /**
     * Determine whether the validator matches a value of the other field
     * against the rule's values.
     *
     * @param  mixed  $other
     * @param  list<string>  $values
     * @param  bool  $boolean
     * @return bool
     */
    public function matches(mixed $other, array $values, bool $boolean): bool
    {
        if ($boolean || is_bool($other)) {
            $values = array_map(static fn (string $value): bool|string => match ($value) {
                'true'  => true,
                'false' => false,
                default => $value,
            }, $values);
        }

        if ($other === null) {
            $values = array_map(static fn (bool|string $value): bool|string|null => is_string($value) && strtolower($value) === 'null' ? null : $value, $values);
        }

        return in_array($other, $values, is_bool($other) || $other === null); // @phpstan-ignore function.strict
    }

    /**
     * List the values the other field's schema admits that the validator
     * matches against the rule's values.
     *
     * The values a schema lists are each tested; otherwise each form a rule
     * value may take, and each value the boolean rule accepts where the field
     * has it, is tested against the schema's types.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $values
     * @param  bool  $boolean
     * @return list<mixed>
     */
    public function matching(array $schema, array $values, bool $boolean): array
    {
        $matching = [];

        foreach ($this->candidates($schema, $values, $boolean) as $candidate) {
            if (in_array($candidate, $matching, true) || !$this->matches($candidate, $values, $boolean)) {
                continue;
            }

            $matching[] = $candidate;
        }

        return $matching;
    }

    /**
     * List the values the other field's schema admits that the accepted or
     * declined rule admits.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  'accepted'|'declined'  $rule
     * @return list<mixed>
     */
    public function accepting(array $schema, string $rule): array
    {
        $admitted   = self::ACCEPTANCE_VALUES[$rule];
        $candidates = $this->listed($schema) ?? $admitted;
        $types      = $this->types($schema);

        return array_values(array_filter($candidates, fn (mixed $value): bool => in_array($value, $admitted, true) && $this->isOfAny($value, $types)));
    }

    /**
     * List the values of the other field to test.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $values
     * @param  bool  $boolean
     * @return array<array-key, mixed>
     */
    private function candidates(array $schema, array $values, bool $boolean): array
    {
        $listed = $this->listed($schema);

        if ($listed !== null) {
            return $listed;
        }

        $candidates = [];

        foreach ($values as $value) {
            $candidates[] = $value;

            if (!is_numeric($value)) {
                continue;
            }

            $candidates[] = $this->number($value);
        }

        $types = $this->types($schema);

        return array_filter([...$candidates, ...($boolean ? self::BOOLEAN_VALUES : [true, false]), null], fn (mixed $candidate): bool => $this->isOfAny($candidate, $types));
    }

    /**
     * Read the values a schema lists, a nullable wrapper's with null.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>|null
     */
    private function listed(array $schema): ?array
    {
        if (is_array($schema['enum'] ?? null)) {
            return $schema['enum'];
        }

        $alternatives = $schema['anyOf'] ?? null;

        if (!is_array($alternatives) || array_slice($alternatives, 1) !== [['type' => 'null']]) {
            return null;
        }

        $listing = $alternatives[0] ?? null;

        return is_array($listing) && is_array($listing['enum'] ?? null) ? [...$listing['enum'], null] : null;
    }

    /**
     * Read the JSON types a schema admits, any when it names none.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private function types(array $schema): array
    {
        return array_key_exists('type', $schema) ? (array) $schema['type'] : self::ANY_TYPE;
    }

    /**
     * Read a numeric rule value as the number it equals, an integer where it is
     * one exactly.
     *
     * @param  numeric-string  $value
     * @return float|int
     */
    private function number(string $value): float|int
    {
        $number = 0 + $value;

        return fmod($number, 1.0) === 0.0 && abs($number) < self::EXACT_INTEGER_LIMIT ? (int) $number : $number;
    }

    /**
     * Determine whether a value is of any of the given JSON types.
     *
     * @param  mixed  $value
     * @param  array<array-key, mixed>  $types
     * @return bool
     */
    private function isOfAny(mixed $value, array $types): bool
    {
        $type = match (true) {
            is_string($value) => 'string',
            is_int($value)    => 'integer',
            is_float($value)  => 'number',
            is_bool($value)   => 'boolean',
            default           => 'null',
        };

        return in_array($type, $types, true) || ($type === 'integer' && in_array('number', $types, true));
    }
}
