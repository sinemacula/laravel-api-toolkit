<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Carries the schema a rule object describes from the rule normaliser to the
 * translator, with the class of the rule describing it.
 *
 * Encoded as JSON so the schema's values keep their type.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RuleSchemaToken
{
    /** The rule name the token is written under */
    public const string NAME = 'rule-schema';

    /**
     * Build the token carrying the schema a rule describes.
     *
     * @param  string  $rule
     * @param  array<array-key, mixed>  $schema
     * @return string
     */
    public function token(string $rule, array $schema): string
    {
        // A value JSON cannot encode is carried as null, which no keyword takes
        $schema = array_map(static fn (mixed $value): mixed => json_encode($value) === false ? null : $value, $schema);

        return self::NAME . ':' . json_encode(['rule' => $rule, 'schema' => $schema], JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Read the rule and schema from a token's argument, or null when it holds
     * neither.
     *
     * @param  string  $argument
     * @return array{rule: string, schema: array<array-key, mixed>}|null
     */
    public function read(string $argument): ?array
    {
        $declared = json_decode($argument, true);

        if (!is_array($declared) || !is_string($declared['rule'] ?? null) || !is_array($declared['schema'] ?? null)) {
            return null;
        }

        return ['rule' => $declared['rule'], 'schema' => $declared['schema']];
    }
}
