<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Schema\ValueConditionBuilder;
use Tests\TestCase;

/**
 * Tests for the value condition builder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ValueConditionBuilder::class)]
final class ValueConditionBuilderTest extends TestCase
{
    /** The schema of the field the sign-in rules depend on */
    private const array METHOD = ['method' => ['enum' => ['password', 'passkey']]];

    /**
     * Test that a required_if rule requires its field while the other field
     * holds the value.
     *
     * @return void
     */
    public function testRequiredIfRequiresTheFieldWhileTheOtherHoldsTheValue(): void
    {
        self::assertSame([
            'conditions' => [['if' => ['properties' => ['method' => ['const' => 'password']], 'required' => ['method']], 'then' => ['required' => ['email']]]],
            'required'   => [],
            'prohibited' => [],
        ], $this->build([$this->rule('required_if', 'email', 'password')], self::METHOD));
    }

    /**
     * Test that unless rules require and prohibit their fields in the else
     * branch.
     *
     * @return void
     */
    public function testUnlessRulesFillTheElseBranch(): void
    {
        $built = $this->build([$this->rule('required_unless', 'email', 'passkey'), $this->rule('prohibited_unless', 'code', 'passkey')], self::METHOD);

        self::assertSame([
            ['if' => ['properties' => ['method' => ['const' => 'passkey']], 'required' => ['method']], 'else' => ['properties' => ['code' => false], 'required' => ['email']]],
        ], $built['conditions']);
    }

    /**
     * Test that the rules naming one field and value share one condition, one
     * for each value.
     *
     * @return void
     */
    public function testRulesOnOneFieldAndValueShareOneCondition(): void
    {
        $built = $this->build([
            $this->rule('required_if', 'email', 'password'),
            $this->rule('prohibited_unless', 'email', 'password'),
            $this->rule('required_if', 'password', 'password'),
            $this->rule('prohibited_unless', 'password', 'password'),
            $this->rule('prohibited_if', 'challenge', 'password'),
            $this->rule('required_if', 'challenge', 'passkey'),
            $this->rule('required_if', 'challenge', 'passkey'),
        ], self::METHOD);

        self::assertSame([
            [
                'if'   => ['properties' => ['method' => ['const' => 'password']], 'required' => ['method']],
                'then' => ['properties' => ['challenge' => false], 'required' => ['email', 'password']],
                'else' => ['properties' => ['email' => false, 'password' => false]],
            ],
            ['if' => ['properties' => ['method' => ['const' => 'passkey']], 'required' => ['method']], 'then' => ['required' => ['challenge']]],
        ], $built['conditions']);
    }

    /**
     * Test that several matching values are listed as an enum, in any order of
     * the rule's values.
     *
     * @return void
     */
    public function testSeveralMatchingValuesShareAnEnum(): void
    {
        $rules = [$this->rule('required_if', 'email', 'password', 'passkey'), $this->rule('required_if', 'name', 'passkey', 'password')];
        $built = $this->build($rules, ['method' => ['type' => 'string']]);

        self::assertSame([
            ['if' => ['properties' => ['method' => ['enum' => ['password', 'passkey']]], 'required' => ['method']], 'then' => ['required' => ['email', 'name']]],
        ], $built['conditions']);
    }

    /**
     * Test that values of mixed types share a condition in any order of the
     * rule's values.
     *
     * @return void
     */
    public function testMixedMatchingValuesShareAConditionInAnyOrder(): void
    {
        $built   = $this->build([$this->rule('required_if', 'email', '1', 'true'), $this->rule('required_if', 'name', 'true', '1')], ['method' => []]);
        $numeric = $this->build([$this->rule('required_if', 'email', '10', '1e1'), $this->rule('required_if', 'name', '1e1', '10')], ['method' => []]);

        self::assertSame([
            ['if' => ['properties' => ['method' => ['enum' => ['1', 1, 'true', true]]], 'required' => ['method']], 'then' => ['required' => ['email', 'name']]],
        ], $built['conditions']);
        self::assertSame([
            ['if' => ['properties' => ['method' => ['enum' => ['10', 10, '1e1']]], 'required' => ['method']], 'then' => ['required' => ['email', 'name']]],
        ], $numeric['conditions']);
    }

    /**
     * Test that each field and set of matching values has a condition of its
     * own.
     *
     * @return void
     */
    public function testEachFieldAndSetOfValuesHasItsOwnCondition(): void
    {
        $built = (new ValueConditionBuilder)->build([
            ['rule' => 'required_if', 'field' => 'email', 'other' => 'method', 'values' => ['password', 'passkey']],
            ['rule' => 'required_if', 'field' => 'name', 'other' => 'method', 'values' => ['passkey']],
            ['rule' => 'required_if', 'field' => 'code', 'other' => 'channel', 'values' => ['passkey']],
        ], [...self::METHOD, 'channel' => ['type' => 'string']], []);

        self::assertSame([
            ['if' => ['properties' => ['method' => ['enum' => ['password', 'passkey']]], 'required' => ['method']], 'then' => ['required' => ['email']]],
            ['if' => ['properties' => ['method' => ['const' => 'passkey']], 'required' => ['method']], 'then' => ['required' => ['name']]],
            ['if' => ['properties' => ['channel' => ['const' => 'passkey']], 'required' => ['channel']], 'then' => ['required' => ['code']]],
        ], $built['conditions']);
    }

    /**
     * Test that a null value lets an absent field satisfy the condition, but
     * never a required_if rule's.
     *
     * @return void
     */
    public function testNullValueDropsThePresenceGuardExceptOnRequiredIf(): void
    {
        $built = $this->build(
            [$this->rule('prohibited_if', 'email', 'null'), $this->rule('required_if', 'name', 'null')],
            ['note' => ['type' => ['string', 'null']]],
            'note',
        );

        self::assertSame([
            ['if' => ['properties' => ['note' => ['enum' => ['null', null]]]], 'then' => ['properties' => ['email' => false]]],
            ['if' => ['properties' => ['note' => ['enum' => ['null', null]]], 'required' => ['note']], 'then' => ['required' => ['name']]],
        ], $built['conditions']);
    }

    /**
     * Test that a value the other field never holds drops the if rules and
     * applies the unless rules whatever it holds.
     *
     * @return void
     */
    public function testUnreachableValueAppliesOnlyTheUnlessRules(): void
    {
        self::assertSame(['conditions' => [], 'required' => ['email'], 'prohibited' => ['code']], $this->build([
            $this->rule('required_if', 'name', 'other'),
            $this->rule('prohibited_if', 'name', 'other'),
            $this->rule('required_unless', 'email', 'other'),
            $this->rule('required_unless', 'email', 'other'),
            $this->rule('prohibited_unless', 'code', 'other'),
        ], self::METHOD));
    }

    /**
     * Test that a null value the other field never holds matches only its
     * absence.
     *
     * @return void
     */
    public function testUnreachableNullValueMatchesTheOtherFieldsAbsence(): void
    {
        $built = $this->build([$this->rule('prohibited_unless', 'email', 'null')], self::METHOD);

        self::assertSame([['if' => ['properties' => ['method' => false]], 'else' => ['properties' => ['email' => false]]]], $built['conditions']);
    }

    /**
     * Test that a boolean other field reads true and false as booleans, which
     * the values the boolean rule accepts match loosely.
     *
     * @return void
     */
    public function testBooleanOtherFieldReadsTrueAndFalseAsBooleans(): void
    {
        $rules = [$this->rule('required_if', 'email', 'false')];

        $boolean = $this->build($rules, ['method' => []], 'method', ['boolean'])['conditions'][0]['if'];
        $string  = $this->build($rules, ['method' => []])['conditions'][0]['if'];

        self::assertSame(['properties' => ['method' => ['enum' => [false, 0, '0']]], 'required' => ['method']], $boolean);
        self::assertSame(['properties' => ['method' => ['enum' => ['false', false]]], 'required' => ['method']], $string);
    }

    /**
     * Build the conditions of the given rules over the given properties.
     *
     * @param  list<array{rule: string, field: string, values: list<string>}>  $rules
     * @param  array<string, mixed>  $properties
     * @param  string  $other
     * @param  list<string>  $tokens
     * @return array{conditions: list<array<string, mixed>>, required: list<string>, prohibited: list<string>}
     */
    private function build(array $rules, array $properties, string $other = 'method', array $tokens = []): array
    {
        $rules = array_map(static fn (array $rule): array => ['rule' => $rule['rule'], 'field' => $rule['field'], 'other' => $other, 'values' => $rule['values']], $rules);

        return (new ValueConditionBuilder)->build($rules, $properties, [$other => $tokens]);
    }

    /**
     * Build a value rule of a field.
     *
     * @param  string  $rule
     * @param  string  $field
     * @param  string  ...$values
     * @return array{rule: string, field: string, values: list<string>}
     */
    private function rule(string $rule, string $field, string ...$values): array
    {
        return ['rule' => $rule, 'field' => $field, 'values' => array_values($values)];
    }
}
