<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Documents the keys an array field's `required_array_keys` rules require.
 *
 * A list holds only indices, so it meets such a rule by its length, and cannot
 * meet one naming any other key.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RequiredArrayKeys
{
    /** The pattern of a key a list can hold */
    private const string INDEX_PATTERN = '/^(0|[1-9]\d*)$/D';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RuleArguments  $arguments
     */
    public function __construct(

        /** The reader of the arguments a rule is given. */
        private RuleArguments $arguments = new RuleArguments,
    ) {}

    /**
     * Determine whether the rules require a key no list can hold.
     *
     * @param  list<string>  $tokens
     * @return bool
     */
    public function hasNamedKey(array $tokens): bool
    {
        return preg_grep(self::INDEX_PATTERN, $this->keys($tokens), PREG_GREP_INVERT) !== [];
    }

    /**
     * Require the keys in each form the field's schema documents.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @return array<string, mixed>
     */
    public function apply(array $schema, array $tokens): array
    {
        $keys = $this->keys($tokens);

        if ($keys === []) {
            return $schema;
        }

        if (isset($schema['type']) && $this->hasNamedKey($tokens)) {
            $schema = $this->withoutListForm($schema);
        }

        $types = (array) ($schema['type'] ?? []);

        if (in_array('object', $types, true)) {
            $schema = $this->withRequired($schema, $keys);
        }

        if (in_array('array', $types, true)) {
            $schema['minItems'] = max($schema['minItems'] ?? 0, max(array_map(intval(...), $keys)) + 1);
        }

        return $schema;
    }

    /**
     * Require the keys of the object form, each documented as a property unless
     * the object already describes any other key.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function withRequired(array $schema, array $keys): array
    {
        /** @var list<string> $required */
        $required = $schema['required'] ?? [];

        $schema['required'] = array_values(array_unique([...$required, ...$keys]));

        if (!isset($schema['additionalProperties'])) {
            /** @var array<array-key, mixed> $properties */
            $properties = $schema['properties'] ?? [];

            $schema['properties'] = $properties + array_fill_keys($keys, []);
        }

        return $schema;
    }

    /**
     * Keep only the object form of an array field, where its list items are the
     * values of any key.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function withoutListForm(array $schema): array
    {
        if (isset($schema['items'])) {
            $schema['additionalProperties'] ??= $schema['items'];
        }

        $schema['type'] = in_array('null', (array) $schema['type'], true) ? ['object', 'null'] : 'object';

        unset($schema['items'], $schema['minItems'], $schema['maxItems'], $schema['uniqueItems']);

        return $schema;
    }

    /**
     * Read the keys every `required_array_keys` rule names.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function keys(array $tokens): array
    {
        $keys = [];

        foreach ($this->arguments->of($tokens, 'required_array_keys') as $argument) {
            $keys = [...$keys, ...array_map(strval(...), str_getcsv($argument, ',', '"', '\\'))];
        }

        return $keys;
    }
}
