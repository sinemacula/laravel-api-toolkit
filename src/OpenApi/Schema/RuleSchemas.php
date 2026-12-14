<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;

/**
 * Merges the schemas a field's rule objects describe into the schema its rules
 * give it.
 *
 * A bound the rules already set keeps the tighter value, as the validator
 * enforces both.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RuleSchemas
{
    /** The keywords a rule may describe, mapped to the types they apply to, none meaning any */
    private const array KEYWORDS = [
        'format'           => [],
        'pattern'          => ['string'],
        'minLength'        => ['string'],
        'maxLength'        => ['string'],
        'contentMediaType' => ['string'],
        'contentEncoding'  => ['string'],
        'minimum'          => ['integer', 'number'],
        'maximum'          => ['integer', 'number'],
        'exclusiveMinimum' => ['integer', 'number'],
        'exclusiveMaximum' => ['integer', 'number'],
        'multipleOf'       => ['integer', 'number'],
        'minItems'         => ['array'],
        'maxItems'         => ['array'],
        'uniqueItems'      => ['array'],
        'minProperties'    => ['object'],
        'maxProperties'    => ['object'],
    ];

    /** The bounds whose tighter value is the larger */
    private const array LOWER_BOUNDS = ['minLength', 'minimum', 'exclusiveMinimum', 'minItems', 'minProperties'];

    /** The bounds whose tighter value is the smaller */
    private const array UPPER_BOUNDS = ['maxLength', 'maximum', 'exclusiveMaximum', 'maxItems', 'maxProperties'];

    /** The message for a rule on a prohibited field */
    private const string PROHIBITED_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s describes a field its rules prohibit.';

    /** The message for a rule on a field the schema never documents */
    private const string UNPLACED_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s describes no field its rules document.';

    /** The message for a rule on a field whose values an enum component lists */
    private const string ENUM_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s describes a field its rules give an enum.';

    /** The message for a keyword a rule may not describe */
    private const string KEYWORD_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s holds [%s], which a rule cannot describe.';

    /** The message for a value its keyword cannot take */
    private const string VALUE_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s gives [%s] a value the keyword cannot take.';

    /** The message for a keyword no type of the field takes */
    private const string TYPE_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s sets [%s], which no type its rules give takes.';

    /** The message for a keyword the rules already set to another value */
    private const string CONFLICT_MESSAGE = 'The schema of the rule [%s] on the field [%s] of %s sets [%s] to a value its rules already set otherwise.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemaToken  $token
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldLocator  $locator
     */
    public function __construct(

        /** The reader of the schema a rule object's token carries. */
        private RuleSchemaToken $token = new RuleSchemaToken,

        /** The finder of the node each rules key names. */
        private FieldLocator $locator = new FieldLocator,
    ) {}

    /**
     * Merge the schema each of the field's rule objects describes into the
     * schema its rules give it, in turn.
     *
     * @param  array<string, mixed>|false  $leaf
     * @param  list<string>  $tokens
     * @param  string  $field
     * @param  string  $owner
     * @return array<string, mixed>|false
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    public function merge(array|false $leaf, array $tokens, string $field, string $owner): array|false
    {
        foreach ($this->declarations($tokens) as ['rule' => $rule, 'schema' => $schema]) {

            $fail = static fn (string $message, int|string ...$keyword): FieldDocumentationException => new FieldDocumentationException(
                sprintf($message, $rule, $field, $owner, ...$keyword),
            );

            if ($leaf === false) {
                throw $fail(self::PROHIBITED_MESSAGE);
            }

            if ($this->isEnumReference($leaf)) {
                throw $fail(self::ENUM_MESSAGE);
            }

            foreach ($schema as $keyword => $value) {
                $leaf = $this->mergeKeyword($leaf, $keyword, $value, $fail);
            }
        }

        return $leaf;
    }

    /**
     * Assert that every field carrying a rule object's schema is a field the
     * schema documents.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, list<string>>  $normalised
     * @param  string  $owner
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    public function assertPlaced(array $schema, array $normalised, string $owner): void
    {
        foreach ($normalised as $field => $tokens) {

            $declarations = $this->declarations($tokens);

            if ($declarations === []) {
                continue;
            }

            $path = $this->locator->locate($schema, (string) $field);

            if ($path === null || $this->locator->read($schema, $path) === false) {
                throw new FieldDocumentationException(sprintf(self::UNPLACED_MESSAGE, $declarations[0]['rule'], $field, $owner));
            }
        }
    }

    /**
     * Merge one keyword a rule describes into the field's schema.
     *
     * @param  array<string, mixed>  $leaf
     * @param  int|string  $keyword
     * @param  mixed  $value
     * @param  \Closure(string, int|string...): \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException  $fail
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function mergeKeyword(array $leaf, int|string $keyword, mixed $value, \Closure $fail): array
    {
        if (!array_key_exists($keyword, self::KEYWORDS)) {
            throw $fail(self::KEYWORD_MESSAGE, $keyword);
        }

        if (!$this->accepts($keyword, $value)) {
            throw $fail(self::VALUE_MESSAGE, $keyword);
        }

        /** @var list<string> $types */
        $types = (array) ($leaf['type'] ?? []);

        if ($types !== [] && self::KEYWORDS[$keyword] !== [] && array_intersect($types, self::KEYWORDS[$keyword]) === []) {
            throw $fail(self::TYPE_MESSAGE, $keyword);
        }

        $merged = $this->combine($keyword, $leaf, $value);

        if ($merged === null) {
            throw $fail(self::CONFLICT_MESSAGE, $keyword);
        }

        $leaf[$keyword] = $merged;

        return $leaf;
    }

    /**
     * Determine whether a keyword takes the value.
     *
     * A binary format is refused, as it documents an uploaded file.
     *
     * @param  string  $keyword
     * @param  mixed  $value
     * @return bool
     */
    private function accepts(string $keyword, mixed $value): bool
    {
        $isNumber = is_int($value) || is_float($value);

        return match ($keyword) {
            'format'                                                     => is_string($value) && $value !== '' && $value !== 'binary',
            'pattern'                                                    => is_string($value),
            'contentMediaType', 'contentEncoding'                        => is_string($value) && $value !== '',
            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum' => $isNumber,
            'multipleOf'                                                 => $isNumber && $value > 0,
            'uniqueItems'                                                => is_bool($value),
            default                                                      => is_int($value) && $value >= 0,
        };
    }

    /**
     * Combine the values the rules give a keyword with the one a rule
     * describes, null when they contradict each other.
     *
     * @param  string  $keyword
     * @param  array<string, mixed>  $leaf
     * @param  mixed  $value
     * @return mixed
     */
    private function combine(string $keyword, array $leaf, mixed $value): mixed
    {
        $current = $leaf[$keyword] ?? null;
        $given   = $this->given($keyword, $leaf);

        return match (true) {
            $given === []                                => $value,
            in_array($keyword, self::LOWER_BOUNDS, true) => max($current, $value),
            in_array($keyword, self::UPPER_BOUNDS, true) => min($current, $value),
            $keyword === 'uniqueItems'                   => $current === true || $value === true,
            in_array($value, $given, true)               => $value,
            default                                      => null,
        };
    }

    /**
     * Read the value the rules give a keyword on the field, else the values the
     * subschemas they split it into give it.
     *
     * @param  string  $keyword
     * @param  array<string, mixed>  $leaf
     * @return list<mixed>
     */
    private function given(string $keyword, array $leaf): array
    {
        if (isset($leaf[$keyword])) {
            return [$leaf[$keyword]];
        }

        /** @var list<array<array-key, mixed>> $subschemas */
        $subschemas = [...(array) ($leaf['allOf'] ?? []), ...(array) ($leaf['anyOf'] ?? [])];

        return array_column($subschemas, $keyword);
    }

    /**
     * Determine whether the schema references an enum component, alone or
     * beside null.
     *
     * @param  array<string, mixed>  $leaf
     * @return bool
     */
    private function isEnumReference(array $leaf): bool
    {
        return isset($leaf['$ref']) || isset($leaf['anyOf'][0]['$ref']);
    }

    /**
     * Read the rule and schema each of the field's rule-schema tokens carries.
     *
     * @param  list<string>  $tokens
     * @return list<array{rule: string, schema: array<array-key, mixed>}>
     */
    private function declarations(array $tokens): array
    {
        $declarations = [];

        foreach ($tokens as $token) {

            $parts    = explode(':', $token, 2);
            $declared = $parts[0] === RuleSchemaToken::NAME ? $this->token->read($parts[1] ?? '') : null;

            if ($declared === null) {
                continue;
            }

            $declarations[] = $declared;
        }

        return $declarations;
    }
}
