<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Builds the if/then/else conditions an object's rules on the value of another
 * field express.
 *
 * Rules naming one field and matching the same of its values share a single
 * condition, an `_if` rule applying in its `then` and an `_unless` rule in its
 * `else`. A prohibited field is the false schema there. When neither a value
 * the field may take nor its absence matches, an `_if` rule never applies and
 * an `_unless` rule always does.
 *
 * @phpstan-import-type Definition from \SineMacula\ApiToolkit\OpenApi\Schema\ValuePresenceRules
 *
 * @phpstan-type ValueRule array{definition: Definition, field: string, other: string, values: list<string>}
 * @phpstan-type Branch array{required: list<string>, prohibited: list<string>}
 * @phpstan-type Block array{
 *     if: array<string, mixed>,
 *     then: array{required: list<string>, prohibited: list<string>},
 *     else: array{required: list<string>, prohibited: list<string>},
 * }
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ValueConditionBuilder
{
    /** The branch of a condition before any rule adds to it */
    private const array EMPTY_BRANCH = ['required' => [], 'prohibited' => []];

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DependentRuleValues  $values
     */
    public function __construct(

        /** The reader of which values of another field a rule matches. */
        private DependentRuleValues $values = new DependentRuleValues,
    ) {}

    /**
     * Build the conditions the rules express, with the fields they require or
     * prohibit unconditionally.
     *
     * @param  list<ValueRule>  $rules
     * @param  array<array-key, mixed>  $properties
     * @param  array<array-key, list<string>>  $tokens
     * @return array{conditions: list<array<string, mixed>>, required: list<string>, prohibited: list<string>}
     */
    public function build(array $rules, array $properties, array $tokens): array
    {
        $blocks = [];
        $always = self::EMPTY_BRANCH;

        foreach ($rules as $rule) {

            $condition = $this->condition($rule, $properties, $tokens);
            $branch    = $rule['definition']['branch'];

            if ($condition === null) {
                $always = $branch === 'else' ? $this->with($always, $rule) : $always;

                continue;
            }

            $key = $condition['key'];

            $blocks[$key] ??= ['if' => $condition['if'], 'then' => self::EMPTY_BRANCH, 'else' => self::EMPTY_BRANCH];
            $blocks[$key][$branch] = $this->with($blocks[$key][$branch], $rule);
        }

        return ['conditions' => array_values(array_map($this->block(...), $blocks)), ...$always];
    }

    /**
     * Build the condition that the rule's other field holds a matching value,
     * or is absent where its absence matches, keyed by the field, the values
     * and whether it must be sent; null when the condition never holds.
     *
     * Only a rule comparing values may match an absent field, and only when one
     * of them is null.
     *
     * @param  ValueRule  $rule
     * @param  array<array-key, mixed>  $properties
     * @param  array<array-key, list<string>>  $tokens
     * @return array{key: string, if: array<string, mixed>}|null
     */
    private function condition(array $rule, array $properties, array $tokens): ?array
    {
        $other      = $rule['other'];
        $comparison = $rule['definition']['comparison'];
        $boolean    = in_array('boolean', $tokens[$other] ?? [], true);
        $schema     = is_array($properties[$other]) ? $properties[$other] : [];
        $present    = $comparison !== 'values' || !$this->values->matches(null, $rule['values'], $boolean);

        $matching = match ($comparison) {
            'accepted', 'declined' => $this->values->accepting($schema, $comparison),
            default                => $this->values->matching($schema, $rule['values'], $boolean),
        };

        if ($matching === [] && $present) {
            return null;
        }

        $value = match (count($matching)) {
            0       => false,
            1       => ['const' => $matching[0]],
            default => ['enum' => $matching],
        };

        return [
            'key' => json_encode([$other, $this->sorted($matching), $present], JSON_THROW_ON_ERROR),
            'if'  => ['properties' => [$other => $value], ...($present ? ['required' => [$other]] : [])],
        ];
    }

    /**
     * Fold a collected block into its condition, leaving out an empty branch.
     *
     * @param  Block  $block
     * @return array<string, mixed>
     */
    private function block(array $block): array
    {
        $condition = ['if' => $block['if']];

        foreach (['then', 'else'] as $branch) {

            $schema = array_filter([
                'properties' => array_fill_keys($block[$branch]['prohibited'], false),
                'required'   => $block[$branch]['required'],
            ], static fn (array $keyword): bool => $keyword !== []);

            if ($schema === []) {
                continue;
            }

            $condition[$branch] = $schema;
        }

        return $condition;
    }

    /**
     * Add the rule's field to the branch once, as required or prohibited.
     *
     * @param  Branch  $branch
     * @param  ValueRule  $rule
     * @return Branch
     */
    private function with(array $branch, array $rule): array
    {
        $kind = $rule['definition']['effect'];

        if (!in_array($rule['field'], $branch[$kind], true)) {
            $branch[$kind][] = $rule['field'];
        }

        return $branch;
    }

    /**
     * Order matching values so the same set always reads alike.
     *
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $encoded = array_map(static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR), $values);

        sort($encoded);

        return $encoded;
    }
}
