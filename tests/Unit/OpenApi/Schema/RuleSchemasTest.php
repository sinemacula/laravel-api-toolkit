<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemas;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemaToken;

/**
 * Tests for the merger of the schemas a field's rule objects describe.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RuleSchemas::class)]
final class RuleSchemasTest extends TestCase
{
    /** The class of the rule describing the schema */
    private const string RULE = 'App\Rules\Endpoint';

    /** The opening every message of a rule on the field shares */
    private const string PREFIX = 'The schema of the rule [App\Rules\Endpoint] on the field [endpoint] of ' . self::class;

    /**
     * Provide each keyword with a value it takes, a type it applies to and one
     * it does not.
     *
     * @return iterable<string, array{string, mixed, string, string}>
     */
    public static function keywordProvider(): iterable
    {
        yield 'pattern' => ['pattern', '^a', 'string', 'integer'];
        yield 'minLength' => ['minLength', 0, 'string', 'integer'];
        yield 'maxLength' => ['maxLength', 5, 'string', 'array'];
        yield 'contentMediaType' => ['contentMediaType', 'application/json', 'string', 'object'];
        yield 'contentEncoding' => ['contentEncoding', 'base64', 'string', 'number'];
        yield 'minimum' => ['minimum', -1, 'integer', 'string'];
        yield 'maximum' => ['maximum', 5.5, 'number', 'string'];
        yield 'exclusiveMinimum' => ['exclusiveMinimum', -0.5, 'number', 'boolean'];
        yield 'exclusiveMaximum' => ['exclusiveMaximum', 9.5, 'integer', 'array'];
        yield 'multipleOf' => ['multipleOf', 0.5, 'number', 'string'];
        yield 'minItems' => ['minItems', 1, 'array', 'string'];
        yield 'maxItems' => ['maxItems', 3, 'array', 'object'];
        yield 'uniqueItems' => ['uniqueItems', true, 'array', 'string'];
        yield 'minProperties' => ['minProperties', 1, 'object', 'array'];
        yield 'maxProperties' => ['maxProperties', 2, 'object', 'string'];
    }

    /**
     * Test that a keyword merges onto a field of a type it applies to, and
     * fails on one of no type it applies to, null aside.
     *
     * @param  string  $keyword
     * @param  mixed  $value
     * @param  string  $applies
     * @param  string  $other
     * @return void
     */
    #[DataProvider('keywordProvider')]
    public function testKeywordAppliesOnlyToItsTypes(string $keyword, mixed $value, string $applies, string $other): void
    {
        self::assertSame(['type' => $applies, $keyword => $value], $this->merge(['type' => $applies], [$keyword => $value]));

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(self::PREFIX . ' sets [%s], which no type its rules give takes.', $keyword));

        $this->merge(['type' => [$other, 'null']], [$keyword => $value]);
    }

    /**
     * Test that a format applies to a field of any type, and a field its rules
     * give no type takes any keyword.
     *
     * @return void
     */
    public function testFormatAndUntypedFieldsTakeAnyKeyword(): void
    {
        self::assertSame(['type' => 'boolean', 'format' => 'flag'], $this->merge(['type' => 'boolean'], ['format' => 'flag']));
        self::assertSame(['minLength' => 1, 'minItems' => 2], $this->merge([], ['minLength' => 1, 'minItems' => 2]));
    }

    /**
     * Test that a nullable field keeps admitting null.
     *
     * @return void
     */
    public function testNullableFieldStaysNullable(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'format' => 'uri', 'pattern' => '^https://'],
            $this->merge(['type' => ['string', 'null']], ['format' => 'uri', 'pattern' => '^https://']),
        );
    }

    /**
     * Provide each keyword with a value it cannot take.
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function malformedProvider(): iterable
    {
        yield 'empty format' => ['format', ''];
        yield 'binary format' => ['format', 'binary'];
        yield 'non-string format' => ['format', 3];
        yield 'non-string pattern' => ['pattern', 3];
        yield 'empty media type' => ['contentMediaType', ''];
        yield 'non-string encoding' => ['contentEncoding', null];
        yield 'numeric string minimum' => ['minimum', '1'];
        yield 'boolean maximum' => ['maximum', true];
        yield 'null exclusive minimum' => ['exclusiveMinimum', null];
        yield 'list exclusive maximum' => ['exclusiveMaximum', [1]];
        yield 'zero divisor' => ['multipleOf', 0];
        yield 'negative divisor' => ['multipleOf', -2];
        yield 'numeric string divisor' => ['multipleOf', '2'];
        yield 'integer uniqueness' => ['uniqueItems', 1];
        yield 'negative length' => ['minLength', -1];
        yield 'fractional length' => ['maxLength', 1.5];
        yield 'numeric string count' => ['minItems', '1'];
        yield 'null count' => ['maxItems', null];
        yield 'whole float count' => ['minProperties', 1.0];
        yield 'negative count' => ['maxProperties', -2];
    }

    /**
     * Test that a keyword given a value it cannot take fails.
     *
     * @param  string  $keyword
     * @param  mixed  $value
     * @return void
     */
    #[DataProvider('malformedProvider')]
    public function testKeywordGivenAValueItCannotTakeFails(string $keyword, mixed $value): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(self::PREFIX . ' gives [%s] a value the keyword cannot take.', $keyword));

        $this->merge([], [$keyword => $value]);
    }

    /**
     * Provide keywords a rule cannot describe.
     *
     * @return iterable<string, array{int|string}>
     */
    public static function disallowedProvider(): iterable
    {
        yield 'type' => ['type'];
        yield 'enum' => ['enum'];
        yield 'const' => ['const'];
        yield 'description' => ['description'];
        yield 'items' => ['items'];
        yield 'list position' => [0];
    }

    /**
     * Test that a keyword a rule cannot describe fails.
     *
     * @param  int|string  $keyword
     * @return void
     */
    #[DataProvider('disallowedProvider')]
    public function testKeywordARuleCannotDescribeFails(int|string $keyword): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(self::PREFIX . ' holds [%s], which a rule cannot describe.', $keyword));

        $this->merge([], [$keyword => 'string']);
    }

    /**
     * Provide bounds the rules already set, each with the value a rule
     * describes and the tighter of the two.
     *
     * @return iterable<string, array{string, float|int, float|int, float|int}>
     */
    public static function boundProvider(): iterable
    {
        yield 'minLength from the rule' => ['minLength', 2, 5, 5];
        yield 'maxLength from the rules' => ['maxLength', 5, 9, 5];
        yield 'minimum from the rules' => ['minimum', 3, 1, 3];
        yield 'maximum from the rule' => ['maximum', 10, 7.5, 7.5];
        yield 'exclusiveMinimum from the rule' => ['exclusiveMinimum', 0, 1, 1];
        yield 'exclusiveMaximum from the rules' => ['exclusiveMaximum', 4, 8, 4];
        yield 'minItems from the rules' => ['minItems', 3, 1, 3];
        yield 'maxItems from the rule' => ['maxItems', 9, 4, 4];
        yield 'minProperties from the rule' => ['minProperties', 1, 2, 2];
        yield 'maxProperties from the rules' => ['maxProperties', 2, 6, 2];
    }

    /**
     * Test that a bound the rules already set keeps the tighter value.
     *
     * @param  string  $keyword
     * @param  float|int  $current
     * @param  float|int  $value
     * @param  float|int  $tighter
     * @return void
     */
    #[DataProvider('boundProvider')]
    public function testBoundTheRulesSetKeepsTheTighterValue(string $keyword, float|int $current, float|int $value, float|int $tighter): void
    {
        self::assertSame([$keyword => $tighter], $this->merge([$keyword => $current], [$keyword => $value]));
    }

    /**
     * Provide unique items already set, each with the value a rule describes.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function uniqueItemsProvider(): iterable
    {
        yield 'demanded, then not' => [true, false];
        yield 'not demanded, then demanded' => [false, true];
        yield 'demanded twice' => [true, true];
    }

    /**
     * Test that unique items demanded once stay demanded.
     *
     * @param  bool  $current
     * @param  bool  $value
     * @return void
     */
    #[DataProvider('uniqueItemsProvider')]
    public function testUniqueItemsDemandedOnceStayDemanded(bool $current, bool $value): void
    {
        self::assertSame(['type' => 'array', 'uniqueItems' => true], $this->merge(['type' => 'array', 'uniqueItems' => $current], ['uniqueItems' => $value]));
    }

    /**
     * Provide single-valued keywords the rules already set, each with a value a
     * rule describes otherwise.
     *
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function conflictProvider(): iterable
    {
        yield 'format' => ['format', 'email', 'uri'];
        yield 'pattern' => ['pattern', '^a', '^b'];
        yield 'multipleOf' => ['multipleOf', 2, 3];
        yield 'multipleOf spelt otherwise' => ['multipleOf', 2.0, 2];
        yield 'contentMediaType' => ['contentMediaType', 'application/json', 'text/csv'];
        yield 'contentEncoding' => ['contentEncoding', 'base64', 'base32'];
    }

    /**
     * Test that a single-valued keyword the rules set otherwise fails.
     *
     * @param  string  $keyword
     * @param  mixed  $current
     * @param  mixed  $value
     * @return void
     */
    #[DataProvider('conflictProvider')]
    public function testSingleValuedKeywordTheRulesSetOtherwiseFails(string $keyword, mixed $current, mixed $value): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(self::PREFIX . ' sets [%s] to a value its rules already set otherwise.', $keyword));

        $this->merge([$keyword => $current], [$keyword => $value]);
    }

    /**
     * Test that a single-valued keyword the rules set alike is accepted.
     *
     * @return void
     */
    public function testSingleValuedKeywordTheRulesSetAlikeIsAccepted(): void
    {
        self::assertSame(['format' => 'uri'], $this->merge(['format' => 'uri'], ['format' => 'uri']));
        self::assertSame(['multipleOf' => 2.0], $this->merge(['multipleOf' => 2.0], ['multipleOf' => 2.0]));
    }

    /**
     * Provide fields whose rules split a single-valued keyword into subschemas.
     *
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function subschemaProvider(): iterable
    {
        yield 'patterns all must match' => [['type' => 'string', 'allOf' => [['pattern' => '^a'], ['pattern' => 'b$']]], 'pattern', 'b$'];
        yield 'formats one must match' => [['type' => 'string', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]], 'format', 'ipv4'];
    }

    /**
     * Test that a single-valued keyword the rules set in a subschema is
     * accepted alike, and fails set otherwise.
     *
     * @param  array<string, mixed>  $leaf
     * @param  string  $keyword
     * @param  string  $alike
     * @return void
     */
    #[DataProvider('subschemaProvider')]
    public function testSingleValuedKeywordTheRulesSetInASubschemaFailsOtherwise(array $leaf, string $keyword, string $alike): void
    {
        self::assertSame([...$leaf, $keyword => $alike], $this->merge($leaf, [$keyword => $alike]));

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(self::PREFIX . ' sets [%s] to a value its rules already set otherwise.', $keyword));

        $this->merge($leaf, [$keyword => 'other']);
    }

    /**
     * Test that a keyword the rules set on the field is compared against that
     * value alone, not the subschemas beside it.
     *
     * @return void
     */
    public function testKeywordTheRulesSetOnTheFieldOutranksItsSubschemas(): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(self::PREFIX . ' sets [format] to a value its rules already set otherwise.');

        $this->merge(['type' => 'string', 'format' => 'ipv6', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]], ['format' => 'ipv4']);
    }

    /**
     * Test that the schemas of several rule objects merge in turn.
     *
     * @return void
     */
    public function testSchemasOfSeveralRulesMergeInTurn(): void
    {
        $tokens = [$this->token('App\Rules\First', ['minLength' => 3]), 'required', $this->token('App\Rules\Second', ['minLength' => 5, 'format' => 'uri'])];

        self::assertSame(['type' => 'string', 'minLength' => 5, 'format' => 'uri'], (new RuleSchemas)->merge(['type' => 'string'], $tokens, 'endpoint', self::class));
    }

    /**
     * Test that a rule contradicting an earlier rule on the field fails, naming
     * the later one.
     *
     * @return void
     */
    public function testRuleContradictingAnEarlierRuleFailsNamingIt(): void
    {
        $tokens = [$this->token('App\Rules\First', ['format' => 'uri']), $this->token('App\Rules\Second', ['format' => 'email'])];

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of the rule [App\Rules\Second] on the field [endpoint] of %s sets [format] to a value its rules already set otherwise.',
            self::class,
        ));

        (new RuleSchemas)->merge([], $tokens, 'endpoint', self::class);
    }

    /**
     * Provide fields whose values an enum component lists.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function enumProvider(): iterable
    {
        yield 'reference' => [['$ref' => '#/components/schemas/Status']];
        yield 'nullable reference' => [['anyOf' => [['$ref' => '#/components/schemas/Status'], ['type' => 'null']]]];
        yield 'narrowed reference' => [['$ref' => '#/components/schemas/Status', 'enum' => ['active']]];
        yield 'nullable narrowed reference' => [['anyOf' => [['$ref' => '#/components/schemas/Status', 'enum' => ['active']], ['type' => 'null']]]];
    }

    /**
     * Test that a rule on a field whose values an enum component lists fails.
     *
     * @param  array<string, mixed>  $leaf
     * @return void
     */
    #[DataProvider('enumProvider')]
    public function testRuleOnAnEnumFieldFails(array $leaf): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(self::PREFIX . ' describes a field its rules give an enum.');

        $this->merge($leaf, ['format' => 'uri']);
    }

    /**
     * Test that a field whose alternatives reference no enum takes a rule's
     * schema.
     *
     * @return void
     */
    public function testFieldWithAlternativesReferencingNoEnumTakesTheSchema(): void
    {
        $leaf = ['type' => 'string', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]];

        self::assertSame([...$leaf, 'pattern' => '^1'], $this->merge($leaf, ['pattern' => '^1']));
    }

    /**
     * Test that a prohibited field is kept without a rule's schema and fails
     * with one.
     *
     * @return void
     */
    public function testProhibitedFieldFailsOnlyWithARuleSchema(): void
    {
        self::assertFalse((new RuleSchemas)->merge(false, ['prohibited'], 'endpoint', self::class));

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(self::PREFIX . ' describes a field its rules prohibit.');

        $this->merge(false, ['format' => 'uri']);
    }

    /**
     * Test that a field without a readable rule schema is left as it is.
     *
     * @return void
     */
    public function testFieldWithoutARuleSchemaIsLeftAsItIs(): void
    {
        $tokens = ['string', RuleSchemaToken::NAME, RuleSchemaToken::NAME . ':{"rule"', 'enum-values:{"rule":"App\\\Rule","schema":{"format":"uri"}}'];

        self::assertSame(['type' => 'string'], (new RuleSchemas)->merge(['type' => 'string'], $tokens, 'endpoint', self::class));
    }

    /**
     * Test that a field carrying a rule's schema passes once the schema
     * documents it, and that one without needs no field.
     *
     * @return void
     */
    public function testPlacedRuleSchemasPass(): void
    {
        $schema = ['type' => 'object', 'properties' => ['endpoint' => ['type' => 'string', 'format' => 'uri']]];

        (new RuleSchemas)->assertPlaced($schema, ['endpoint' => ['string', $this->token(self::RULE, ['format' => 'uri'])], 'ghost' => ['string']], self::class);

        $this->expectNotToPerformAssertions();
    }

    /**
     * Provide schemas leaving a field carrying a rule's schema undocumented.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unplacedProvider(): iterable
    {
        yield 'missing' => [['type' => 'object', 'properties' => ['active' => ['type' => 'boolean']]]];
        yield 'closed off' => [['type' => 'object', 'properties' => ['endpoint' => false]]];
    }

    /**
     * Test that a field carrying a rule's schema the schema leaves undocumented
     * fails, naming the first rule.
     *
     * @param  array<string, mixed>  $schema
     * @return void
     */
    #[DataProvider('unplacedProvider')]
    public function testUnplacedRuleSchemaFails(array $schema): void
    {
        $tokens = [$this->token(self::RULE, ['format' => 'uri']), $this->token('App\Rules\Second', ['pattern' => '^a'])];

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(self::PREFIX . ' describes no field its rules document.');

        (new RuleSchemas)->assertPlaced($schema, ['active' => ['boolean'], 'endpoint' => $tokens], self::class);
    }

    /**
     * Merge one rule's schema into a field of the given schema.
     *
     * @param  array<string, mixed>|false  $leaf
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>|false
     */
    private function merge(array|false $leaf, array $schema): array|false
    {
        return (new RuleSchemas)->merge($leaf, ['string', $this->token(self::RULE, $schema)], 'endpoint', self::class);
    }

    /**
     * Build the token a rule describing the schema contributes.
     *
     * @param  string  $rule
     * @param  array<array-key, mixed>  $schema
     * @return string
     */
    private function token(string $rule, array $schema): string
    {
        return (new RuleSchemaToken)->token($rule, $schema);
    }
}
