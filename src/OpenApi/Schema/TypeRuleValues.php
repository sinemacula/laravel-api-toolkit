<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Reads which values a field's type and `in:` rules accept, never more loosely
 * than the validator. A format rule is read only as accepting a string.
 *
 * A rule is strict when its first parameter is `strict`, parsed as the
 * validator parses it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class TypeRuleValues
{
    /** The rule tokens accepting only a string */
    private const array STRING_RULES = ['string', 'date', 'date_format', 'ip', 'email', 'uuid', 'ulid', 'url', 'ipv4', 'ipv6'];

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\InRuleValues  $inValues
     */
    public function __construct(

        /** The reader resolving an `in:` argument into its values. */
        private InRuleValues $inValues = new InRuleValues,
    ) {}

    /**
     * Keep the values every one of the field's rules accepts.
     *
     * @param  list<string>  $tokens
     * @param  array<int, bool|int|string>  $values
     * @return list<bool|int|string>
     */
    public function accepted(array $tokens, array $values): array
    {
        return array_values(array_filter($values, fn (bool|int|string $value): bool => $this->isAccepted($tokens, $value)));
    }

    /**
     * List each value in the form the given type carries it, keeping the forms
     * the field's rules accept.
     *
     * @param  list<string>  $tokens
     * @param  list<int|string>  $values
     * @param  string|null  $type
     * @return list<bool|int|string>
     */
    public function forms(array $tokens, array $values, ?string $type): array
    {
        $forms = array_map(static fn (int|string $value): bool|int|string|null => match ($type) {
            null                => $value,
            'string'            => (string) $value,
            'integer', 'number' => (string) (int) $value === (string) $value ? (int) $value : null,
            'boolean'           => ['0' => false, '1' => true][$value] ?? null,
            default             => null,
        }, $values);

        return $this->accepted($tokens, array_filter($forms, static fn (bool|int|string|null $form): bool => $form !== null));
    }

    /**
     * Determine whether every one of the field's rules accepts a value.
     *
     * @param  list<string>  $tokens
     * @param  bool|int|string  $value
     * @return bool
     */
    private function isAccepted(array $tokens, bool|int|string $value): bool
    {
        foreach ($tokens as $token) {

            [$rule, $argument] = array_pad(explode(':', $token, 2), 2, '');

            if (!$this->isAcceptedBy($rule, $argument, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether a rule accepts a value, any rule other than a type or
     * in rule accepting every value.
     *
     * @param  string  $rule
     * @param  string  $argument
     * @param  bool|int|string  $value
     * @return bool
     */
    private function isAcceptedBy(string $rule, string $argument, bool|int|string $value): bool
    {
        $strict = str_getcsv($argument, ',', '"', '\\')[0] === 'strict';

        return match ($rule) {
            'integer'                => is_int($value) || !$strict && (string) (int) $value === $value,
            'boolean'                => in_array($value, $strict ? [true, false] : [true, false, 0, 1, '0', '1'], true),
            'numeric'                => is_int($value) || !$strict && is_numeric($value) && (string) ($value + 0) === $value,
            'array', 'file', 'image' => false,
            'in'                     => in_array((string) $value, $this->inValues->forField($argument, 'string'), true),
            default                  => is_string($value) || !in_array($rule, self::STRING_RULES, true),
        };
    }
}
