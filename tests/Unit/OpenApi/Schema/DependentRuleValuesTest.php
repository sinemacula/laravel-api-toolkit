<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Schema\DependentRuleValues;
use Tests\TestCase;

/**
 * Tests for the dependent rule value reader.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DependentRuleValues::class)]
final class DependentRuleValuesTest extends TestCase
{
    /**
     * Provide other-field schemas and rule values with the values that match.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: bool, 3: list<mixed>}>
     */
    public static function matchingProvider(): iterable
    {
        yield 'enum members compared loosely' => [['enum' => ['1', 'a', 2, null]], ['1', '2'], false, ['1', 2]];
        yield 'string literal' => [['type' => 'string'], ['password', '1.0'], false, ['password', '1.0']];
        yield 'repeated value' => [['type' => 'string'], ['a', 'a'], false, ['a']];
        yield 'integer from numeric spellings' => [['type' => 'integer'], ['1', '1.0', '2.5', 'x'], false, [1]];
        yield 'number keeping fractions' => [['type' => 'number'], ['2.5', '1e2'], false, [2.5, 100]];
        yield 'number beyond exact integers' => [['type' => 'number'], ['9007199254740992.0', '1e20'], false, [9.007199254740992E15, 1.0E20]];
        yield 'boolean by type' => [['type' => 'boolean'], ['false', '0'], false, [false]];
        yield 'string false' => [['type' => 'string'], ['false'], false, ['false']];
        yield 'boolean by rule' => [['type' => 'string'], ['false'], true, ['0']];
        yield 'boolean rule on an integer' => [['type' => 'integer'], ['true'], true, [1]];
        yield 'null in any case' => [['type' => ['string', 'null']], ['NuLL'], false, ['NuLL', null]];
        yield 'unknown type' => [[], ['1', 'true', 'null'], false, ['1', 1, 'true', 'null', true, null]];
        yield 'no match' => [['type' => 'integer'], ['x'], false, []];
        yield 'nullable list' => [['anyOf' => [['$ref' => '#/components/schemas/UserLevel', 'enum' => [1, 2, 3]], ['type' => 'null']]], ['2', '3'], false, [2, 3]];
        yield 'nullable list unlisted value' => [['anyOf' => [['enum' => ['active', 'banned']], ['type' => 'null']]], ['inactive'], false, []];
        yield 'nullable list null' => [['anyOf' => [['enum' => ['active', 'banned']], ['type' => 'null']]], ['null'], false, [null]];
        yield 'list beside another type' => [['anyOf' => [['enum' => [2, 3]], ['type' => 'string']]], ['2'], false, ['2', 2]];
        yield 'nullable reference listing nothing' => [['anyOf' => [['$ref' => '#/components/schemas/UserLevel'], ['type' => 'null']]], ['2'], false, ['2', 2]];
    }

    /**
     * Test that the values matching a rule are those the validator matches, of
     * the types the other field admits.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $values
     * @param  bool  $boolean
     * @param  list<mixed>  $expected
     * @return void
     */
    #[DataProvider('matchingProvider')]
    public function testMatchingValuesAreThoseTheValidatorMatches(array $schema, array $values, bool $boolean, array $expected): void
    {
        self::assertSame($expected, (new DependentRuleValues)->matching($schema, $values, $boolean));
    }

    /**
     * Provide other-field schemas with the values its acceptance matches.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: 'accepted'|'declined', 2: list<mixed>}>
     */
    public static function acceptingProvider(): iterable
    {
        yield 'accepted string' => [['type' => 'string'], 'accepted', ['yes', 'on', '1', 'true']];
        yield 'declined string' => [['type' => 'string'], 'declined', ['no', 'off', '0', 'false']];
        yield 'accepted boolean' => [['type' => 'boolean'], 'accepted', [true]];
        yield 'declined integer or null' => [['type' => ['integer', 'null']], 'declined', [0]];
        yield 'accepted number' => [['type' => 'number'], 'accepted', [1]];
        yield 'enum members matched strictly' => [['enum' => ['yes', 'later', '1', 1.0, true, 'TRUE']], 'accepted', ['yes', '1', true]];
        yield 'enum members of the type' => [['type' => 'string', 'enum' => ['yes', true]], 'accepted', ['yes']];
        yield 'untyped' => [[], 'declined', ['no', 'off', '0', 0, false, 'false']];
        yield 'never held' => [['type' => 'array'], 'accepted', []];
        yield 'nullable list' => [['anyOf' => [['enum' => ['yes', 'no']], ['type' => 'null']]], 'accepted', ['yes']];
    }

    /**
     * Test that the values matching an acceptance are those the accepted or
     * declined rule admits, of the types the other field admits.
     *
     * @param  array<string, mixed>  $schema
     * @param  'accepted'|'declined'  $rule
     * @param  list<mixed>  $expected
     * @return void
     */
    #[DataProvider('acceptingProvider')]
    public function testAcceptingValuesAreThoseTheAcceptanceAdmits(array $schema, string $rule, array $expected): void
    {
        self::assertSame($expected, (new DependentRuleValues)->accepting($schema, $rule));
    }

    /**
     * Test that an absent value matches only a rule listing null.
     *
     * @return void
     */
    public function testAbsentValueMatchesOnlyANullValue(): void
    {
        $values = new DependentRuleValues;

        self::assertTrue($values->matches(null, ['x', 'Null'], false));
        self::assertFalse($values->matches(null, ['x', ''], true));
    }
}
