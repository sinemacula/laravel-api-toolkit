<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Builds a single field's JSON-Schema fragment from its normalised tokens.
 *
 * Unrecognised tokens are skipped, so the field survives a constraint it cannot
 * express.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class FieldSchemaBuilder
{
    /** The scalar rule tokens mapped to their JSON-Schema type */
    private const array TYPE_MAP = [
        'string'  => 'string',
        'integer' => 'integer',
        'numeric' => 'number',
        'boolean' => 'boolean',
        'array'   => 'array',
        'file'    => 'string',
        'image'   => 'string',
    ];

    /** The format rule tokens mapped to their JSON-Schema format */
    private const array FORMAT_MAP = [
        'email' => 'email',
        'uuid'  => 'uuid',
        'ulid'  => 'ulid',
        'url'   => 'uri',
        'ipv4'  => 'ipv4',
        'ipv6'  => 'ipv6',
    ];

    /** The rule tokens accepting only a string, beyond the format tokens */
    private const array STRING_RULES = ['date', 'ip'];

    /** The date formats each rendering an RFC 3339 date-time */
    private const array DATE_TIME_FORMATS = [DATE_RFC3339, 'Y-m-d\TH:i:sp', DATE_RFC3339_EXTENDED, 'Y-m-d\TH:i:s.uP'];

    /** The instant a date_format field's example renders */
    private const string EXAMPLE_INSTANT = '2025-01-01T00:00:00Z';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\InRuleValues  $inValues
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumValuesToken  $exactValues
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldPresence  $presence
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\PatternConstraintBuilder  $patterns
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RangeConstraintBuilder  $ranges
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\TypeRuleValues  $typeValues
     */
    public function __construct(

        /** The registry collecting enum classes referenced by a $ref. */
        private EnumSchemaRegistry $enums = new EnumSchemaRegistry,

        /** The reader resolving an `in:` argument into enum values. */
        private InRuleValues $inValues = new InRuleValues,

        /** The reader resolving an `enum-values:` argument into enum values. */
        private EnumValuesToken $exactValues = new EnumValuesToken,

        /** The reader of how the field's rules govern its presence. */
        private FieldPresence $presence = new FieldPresence,

        /** The builder of the field's pattern keywords. */
        private PatternConstraintBuilder $patterns = new PatternConstraintBuilder,

        /** The builder of the field's size, bound and divisor keywords. */
        private RangeConstraintBuilder $ranges = new RangeConstraintBuilder,

        /** The reader of which values the field's type rules accept. */
        private TypeRuleValues $typeValues = new TypeRuleValues,
    ) {}

    /**
     * Build the field schema and presence flag from the field's tokens.
     *
     * A prohibited or missing field is the false schema and never required.
     *
     * @param  list<string>  $tokens
     * @return array{schema: array<string, mixed>|false, required: bool}
     */
    public function build(array $tokens): array
    {
        if ($this->hasToken($tokens, 'prohibited') || $this->hasToken($tokens, 'missing')) {
            return ['schema' => false, 'required' => false];
        }

        return ['schema' => $this->schema($tokens), 'required' => $this->presence->isRequired($tokens)];
    }

    /**
     * Build the schema of a field that may be sent.
     *
     * An enum field references the enum's component when its rules accept some
     * of the values the component lists, and otherwise lists inline the form of
     * each value its own type accepts.
     *
     * @param  list<string>  $tokens
     * @return array<string, mixed>
     */
    private function schema(array $tokens): array
    {
        [$enum, $listed] = $this->enumRule($tokens);

        if ($enum !== null && enum_exists($enum)) {
            $values = $listed ?? array_column(EnumDocumentation::cases($enum), 'value');
            $kept   = $this->typeValues->accepted($tokens, $values);

            if ($kept !== [] || $values === []) {
                return $this->enumReferenceSchema($enum, $tokens, $kept, $listed);
            }

            $listed = $values;
        } elseif ($enum !== null && $enum !== '' && $listed === null) {
            return [];
        }

        $type   = $this->resolveType($tokens);
        $schema = $this->constrainedSchema($tokens, $type, $listed === null ? null : $this->typeValues->forms($tokens, $listed, $type));

        $this->applyNullable($schema, $tokens);

        return $schema;
    }

    /**
     * Build the field's keywords in the given type, listing the given values.
     *
     * @param  list<string>  $tokens
     * @param  string|null  $type
     * @param  list<bool|int|string>|null  $values
     * @return array<string, mixed>
     */
    private function constrainedSchema(array $tokens, ?string $type, ?array $values): array
    {
        $schema = $type === null ? [] : ['type' => $type];

        $this->applyEnum($schema, $tokens, $type, $values);
        $this->applyAcceptance($schema, $tokens, $type);
        $this->applyExclusion($schema, $tokens, $type);
        $this->applyFormat($schema, $tokens);

        $schema = [...$schema, ...$this->patterns->build($tokens, $type)];

        $this->applyBinary($schema, $tokens);

        // A file's size is its kilobytes, which no keyword expresses
        if ($type !== null && !$this->isFile($tokens)) {
            $schema = [...$schema, ...$this->ranges->build($tokens, $type)];
        }

        return $schema;
    }

    /**
     * Build a reference to the enum's named component, registering the enum,
     * beside the field's other keywords and, unless it is whole and accepts
     * every case, the values it accepts.
     *
     * The component refuses null, so a nullable field widens to anyOf.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @param  list<string>  $tokens
     * @param  list<bool|int|string>  $values
     * @param  list<int|string>|null  $listed
     * @return array<string, mixed>
     */
    private function enumReferenceSchema(string $enum, array $tokens, array $values, ?array $listed): array
    {
        $schema = $this->constrainedSchema($tokens, EnumDocumentation::type($enum), $values);

        unset($schema['type']);

        if ($listed === null && $schema['enum'] === array_column(EnumDocumentation::cases($enum), 'value')) {
            unset($schema['enum']);
        }

        $schema = ['$ref' => $this->enums->reference($enum), ...$schema];

        return $this->presence->acceptsNull($tokens)
            ? ['anyOf' => [$schema, ['type' => 'null']]]
            : $schema;
    }

    /**
     * Read the class of the field's enum rule, a whole one before a narrowed
     * one, and the values the field lists when it has no whole one.
     *
     * @param  list<string>  $tokens
     * @return array{0: string|null, 1: list<int|string>|null}
     */
    private function enumRule(array $tokens): array
    {
        $whole = $this->enumClass($tokens, false);

        return $whole !== null
            ? [$whole, null]
            : [$this->enumClass($tokens, true), $this->exactValues->values($this->argument($tokens, EnumValuesToken::NAME) ?? '')];
    }

    /**
     * Read the class of the first whole or narrowed enum rule, a narrowed one's
     * token followed by the values it accepts.
     *
     * @param  list<string>  $tokens
     * @param  bool  $narrowed
     * @return string|null
     */
    private function enumClass(array $tokens, bool $narrowed): ?string
    {
        foreach ($tokens as $index => $token) {
            $parts = explode(':', $token, 2);

            if ($parts[0] === 'enum-class' && str_starts_with($tokens[$index + 1] ?? '', EnumValuesToken::NAME . ':') === $narrowed) {
                return $parts[1] ?? null;
            }
        }

        return null;
    }

    /**
     * Resolve the scalar JSON-Schema type from the first matching type token.
     *
     * @param  list<string>  $tokens
     * @return string|null
     */
    private function resolveType(array $tokens): ?string
    {
        foreach (self::TYPE_MAP as $token => $type) {
            if ($this->hasToken($tokens, $token)) {
                return $type;
            }
        }

        return $this->impliesString($tokens) ? 'string' : null;
    }

    /**
     * Determine whether the field carries a token accepting only a string.
     *
     * @param  list<string>  $tokens
     * @return bool
     */
    private function impliesString(array $tokens): bool
    {
        if ($this->argument($tokens, 'date_format') !== null) {
            return true;
        }

        foreach ([...array_keys(self::FORMAT_MAP), ...self::STRING_RULES] as $token) {
            if ($this->hasToken($tokens, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply the values the field lists, or else an `in:` token's, as its enum.
     *
     * On an array field `in:` constrains the items, since each one is checked.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @param  string|null  $type
     * @param  list<bool|int|string>|null  $exact
     * @return void
     */
    private function applyEnum(array &$schema, array $tokens, ?string $type, ?array $exact): void
    {
        if ($exact !== null) {
            $schema['enum'] = $exact;

            return;
        }

        $values = $this->argument($tokens, 'in');

        if ($values === null || $values === '') {
            return;
        }

        if ($type === 'array') {
            $schema['items'] = ['enum' => $this->inValues->forItems($values)];

            return;
        }

        $schema['enum'] = $this->inValues->forField($values, $type);
    }

    /**
     * Narrow the field's enum to the values an accepted or declined rule
     * admits.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @param  string|null  $type
     * @return void
     */
    private function applyAcceptance(array &$schema, array $tokens, ?string $type): void
    {
        foreach (DependentRuleValues::ACCEPTANCE_VALUES as $rule => $values) {
            if (!$this->hasToken($tokens, $rule)) {
                continue;
            }

            $admitted = $type === null ? $values : array_values(array_filter($values, fn (bool|int|string $value): bool => $this->isOfType($value, $type)));

            $schema['enum'] = is_array($schema['enum'] ?? null)
                ? array_values(array_filter($schema['enum'], static fn (mixed $value): bool => in_array($value, $admitted, true)))
                : $admitted;
        }
    }

    /**
     * Determine whether an acceptance value is of the field's JSON type.
     *
     * @param  bool|int|string  $value
     * @param  string  $type
     * @return bool
     */
    private function isOfType(bool|int|string $value, string $type): bool
    {
        return match ($type) {
            'string'            => is_string($value),
            'integer', 'number' => is_int($value),
            'boolean'           => is_bool($value),
            default             => false,
        };
    }

    /**
     * Apply a `not_in:` token's values as the enum the field must not match.
     *
     * The validator skips a blank string, and null on a nullable field, and
     * refuses an array when any item matches, so an array or untyped field's
     * items are constrained too.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @param  string|null  $type
     * @return void
     */
    private function applyExclusion(array &$schema, array $tokens, ?string $type): void
    {
        $values = $this->argument($tokens, 'not_in');

        if ($values === null) {
            return;
        }

        $refused   = $this->inValues->forExclusion($values, $type === 'array' ? null : $type);
        $skipsNull = $this->presence->acceptsNull($tokens);
        $excluded  = array_values(array_filter(
            $refused,
            static fn (mixed $value): bool => is_string($value) ? trim($value) !== '' : $value !== null || !$skipsNull,
        ));

        if ($type !== 'array' && $excluded !== []) {
            $schema['not'] = ['enum' => $excluded];
        }

        if (!in_array($type, [null, 'array'], true) || $refused === []) {
            return;
        }

        $schema['items']['not'] = ['enum' => $refused];
    }

    /**
     * Apply the field's format tokens.
     *
     * The ip rule admits either address family, and json any encoded value.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @return void
     */
    private function applyFormat(array &$schema, array $tokens): void
    {
        foreach (self::FORMAT_MAP as $token => $format) {
            if (!$this->hasToken($tokens, $token)) {
                continue;
            }

            $schema['format'] = $format;
        }

        if ($this->hasToken($tokens, 'ip')) {
            $schema['anyOf'] = [['format' => 'ipv4'], ['format' => 'ipv6']];
        }

        $this->applyDateFormat($schema, $tokens);

        if (!$this->hasToken($tokens, 'json')) {
            return;
        }

        $schema['contentMediaType'] = 'application/json';
    }

    /**
     * Apply a date_format token's formats: a date or date-time format when
     * every listed format renders that form, and, unless the field lists its
     * values, an example in the first that reads back what it renders.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @return void
     */
    private function applyDateFormat(array &$schema, array $tokens): void
    {
        $argument = $this->argument($tokens, 'date_format');

        if ($argument === null) {
            return;
        }

        $formats = array_map(static fn (?string $format): string => (string) $format, str_getcsv($argument, ',', '"', '\\'));

        if (array_diff($formats, ['Y-m-d']) === []) {
            $schema['format'] = 'date';
        } elseif (array_diff($formats, self::DATE_TIME_FORMATS) === []) {
            $schema['format'] = 'date-time';
        }

        if (array_key_exists('enum', $schema)) {
            return;
        }

        $instant = new \DateTimeImmutable(self::EXAMPLE_INSTANT);

        foreach ($formats as $format) {

            $rendered = $instant->format($format);
            $parsed   = \DateTimeImmutable::createFromFormat('!' . $format, $rendered);

            if ($parsed !== false && $parsed->format($format) === $rendered) {
                $schema['examples'] = [$rendered];

                return;
            }
        }
    }

    /**
     * Mark a file or image field as a binary-format string.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @return void
     */
    private function applyBinary(array &$schema, array $tokens): void
    {
        if (!$this->isFile($tokens)) {
            return;
        }

        $schema['type']   = 'string';
        $schema['format'] = 'binary';
    }

    /**
     * Determine whether the field is an uploaded file.
     *
     * @param  list<string>  $tokens
     * @return bool
     */
    private function isFile(array $tokens): bool
    {
        return $this->hasToken($tokens, 'file') || $this->hasToken($tokens, 'image');
    }

    /**
     * Widen a nullable field's type and enum to admit null.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @return void
     */
    private function applyNullable(array &$schema, array $tokens): void
    {
        if (!$this->presence->acceptsNull($tokens)) {
            return;
        }

        if (isset($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
        }

        if (!isset($schema['enum']) || !is_array($schema['enum'])) {
            return;
        }

        $schema['enum'] = [...$schema['enum'], null];
    }

    /**
     * Determine whether a token with the given rule name is present.
     *
     * @param  list<string>  $tokens
     * @param  string  $name
     * @return bool
     */
    private function hasToken(array $tokens, string $name): bool
    {
        foreach ($tokens as $token) {
            if (explode(':', $token, 2)[0] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the argument of the named rule token.
     *
     * @param  list<string>  $tokens
     * @param  string  $rule
     * @return string|null
     */
    private function argument(array $tokens, string $rule): ?string
    {
        foreach ($tokens as $token) {
            $parts = explode(':', $token, 2);

            if ($parts[0] === $rule) {
                return $parts[1] ?? null;
            }
        }

        return null;
    }
}
