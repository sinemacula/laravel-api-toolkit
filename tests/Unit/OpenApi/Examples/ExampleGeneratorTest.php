<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Opis\JsonSchema\Exceptions\InvalidKeywordException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\Examples\MissingValue;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;

/**
 * Tests for the example generator.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleGenerator::class)]
final class ExampleGeneratorTest extends TestCase
{
    /** The pointer of the body schema every case generates for */
    private const string BODY = '/components/schemas/Body';

    /** The pointer of the component a body references */
    private const string NODE_POINTER = '/components/schemas/Node';

    /** The reference to the component a body references */
    private const string NODE = '#' . self::NODE_POINTER;

    /**
     * Provide schemas and the value each generates.
     *
     * @return iterable<string, array{array<string, mixed>, mixed}>
     */
    public static function valueProvider(): iterable
    {
        yield 'integer' => [['type' => 'integer'], 1];
        yield 'number' => [['type' => 'number'], 1.5];
        yield 'boolean' => [['type' => 'boolean'], true];
        yield 'null' => [['type' => 'null'], null];
        yield 'untyped' => [['description' => 'Anything.'], 'string'];
        yield 'typeless format' => [['format' => 'ipv4'], '192.0.2.1'];
        yield 'list' => [['type' => 'array', 'items' => ['type' => 'integer']], [1]];
        yield 'list of the fewest' => [['type' => 'array', 'items' => ['type' => 'boolean'], 'minItems' => 2], [true, true]];
        yield 'list without items' => [['type' => 'array'], ['string']];
        yield 'list of none' => [['type' => 'array', 'maxItems' => 0], []];
        yield 'typeless list' => [['items' => ['type' => 'integer']], [1]];
        yield 'typeless object' => [['properties' => ['a' => ['type' => 'integer']]], ['a' => 1]];
        yield 'list up to its maximum' => [['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 5], [1]];
        yield 'empty list of undocumented items' => [['type' => 'array', 'items' => ['x-undocumented' => true], 'maxItems' => 0], []];
        yield 'null type when nothing else' => [['type' => ['null', 'string'], 'pattern' => '^x$'], null];
        yield 'true alternative' => [['anyOf' => [true, ['type' => 'integer']]], 'string'];
        yield 'null alternative when nothing else' => [['oneOf' => [['type' => 'string', 'pattern' => '^x$'], ['type' => 'null']]], null];
        yield 'union value after an undocumented alternative' => [
            ['oneOf' => [['x-undocumented' => true], ['type' => 'string'], ['type' => 'string', 'minLength' => 1]]],
            'string',
        ];
        yield 'invalid example' => [['type' => 'integer', 'examples' => ['x']], 1];
        yield 'nullable enum' => [['type' => ['string', 'null'], 'enum' => [null, 'x']], 'x'];
        yield 'null enum value' => [['type' => ['string', 'null'], 'enum' => ['x', null], 'pattern' => '^y$'], null];
        yield 'list of nothing' => [['type' => 'array', 'items' => false], []];
        yield 'true conjunct' => [['allOf' => [true, ['type' => 'integer']]], 1];
        yield 'enum under a conjunct' => [['allOf' => [['enum' => ['a', 'b']], ['enum' => ['c', 'b']]]], 'b'];
        yield 'nullable type' => [['type' => ['null', 'string']], 'string'];
        yield 'null alternative' => [['oneOf' => [['type' => 'null'], ['type' => 'integer', 'minimum' => 7]]], 7];
        yield 'null when nothing else' => [['anyOf' => [['type' => 'string', 'pattern' => '^x$'], ['type' => 'null']]], null];
        yield 'format alternatives' => [['type' => 'string', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]], '192.0.2.1'];
        yield 'object or list' => [['type' => ['object', 'array'], 'properties' => ['a' => ['type' => 'string']], 'minProperties' => 2, 'minItems' => 2], ['string', 'string']];
        yield 'items conjuncts' => [['type' => 'array', 'items' => ['allOf' => [['enum' => ['x', 'y']], ['type' => 'string']]]], ['x']];
        yield 'distinct list' => [['type' => 'array', 'items' => ['enum' => ['x', 'y', 'z']], 'minItems' => 2, 'uniqueItems' => true], ['x', 'y']];
        yield 'distinct list of one' => [['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true], ['string']];
        yield 'unique list with no workable item' => [['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^x$'], 'uniqueItems' => true], []];
    }

    /**
     * Test that each schema generates its deterministic value.
     *
     * @param  array<string, mixed>  $schema
     * @param  mixed  $expected
     * @return void
     */
    #[DataProvider('valueProvider')]
    public function testSchemaGeneratesItsValue(array $schema, mixed $expected): void
    {
        self::assertSame($expected, $this->value($schema));
    }

    /**
     * Test that a request example sends every property that has a value, and
     * never a false one.
     *
     * @return void
     */
    public function testRequestSendsEveryPropertyThatHasAValue(): void
    {
        self::assertSame(['a' => 'string', 'c' => 1], $this->value([
            'type'       => 'object',
            'properties' => ['a' => ['type' => 'string'], 'b' => false, 'c' => ['type' => 'integer'], 'd' => ['type' => 'string', 'pattern' => '^x$']],
            'required'   => ['c'],
        ]));
    }

    /**
     * Test that a request example satisfies the presence rules of its object by
     * sending every field.
     *
     * @return void
     */
    public function testRequestSatisfiesPresenceRules(): void
    {
        self::assertSame(['a' => 'string', 'b' => 'string', 'c' => 'string'], $this->value([
            'type'              => 'object',
            'properties'        => ['a' => ['type' => 'string'], 'b' => ['type' => 'string'], 'c' => ['type' => 'string']],
            'anyOf'             => [['required' => ['a']], ['required' => ['b']]],
            'dependentRequired' => ['a' => ['c']],
            'allOf'             => [['if' => ['required' => ['b']], 'then' => ['required' => ['c']]]],
        ]));
    }

    /**
     * Test that a request falls back to its required properties first up to the
     * maximum, then to the required ones alone.
     *
     * @return void
     */
    public function testRequestFallsBackWithinItsPropertyCount(): void
    {
        $properties = ['a' => ['type' => 'string'], 'b' => ['type' => 'string'], 'c' => ['type' => 'string']];

        self::assertSame(['a' => 'string', 'c' => 'string'], $this->value(['type' => 'object', 'properties' => $properties, 'required' => ['c'], 'maxProperties' => 2]));
        self::assertSame(['a' => 'string', 'b' => 'string'], $this->value(['type' => 'object', 'properties' => $properties, 'required' => ['a'], 'maxProperties' => 2]));
        self::assertSame(['c' => 'string'], $this->value(['type' => 'object', 'properties' => $properties, 'required' => ['c'], 'dependentRequired' => ['a' => ['d']]]));
        self::assertSame(
            ['a' => 'string', 'b' => 'string', 'c' => 'string', 'd' => 'string'],
            $this->value([
                'type'          => 'object',
                'properties'    => [...$properties, 'd' => ['type' => 'string'], 'e' => ['type' => 'string']],
                'required'      => ['b', 'd'],
                'maxProperties' => 4,
            ]),
        );
    }

    /**
     * Test that an object whose candidates its schema all rejects falls back to
     * its first, never to a presence alternative's value.
     *
     * @return void
     */
    public function testRejectedObjectFallsBackToItsFirstCandidate(): void
    {
        self::assertSame(['a' => 'string'], $this->value([
            'type'          => 'object',
            'properties'    => ['a' => ['type' => 'string']],
            'anyOf'         => [['required' => ['a']], ['required' => ['b']]],
            'maxProperties' => 0,
        ]));
        self::assertSame(['a' => 'string'], $this->value(['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a', 'ghost']]));
    }

    /**
     * Test that an optional property its schema rejects is left out, keeping
     * the other optional properties.
     *
     * @return void
     */
    public function testRejectedOptionalPropertyIsLeftOut(): void
    {
        self::assertSame(['id' => 1, 'name' => 'string'], $this->value([
            'type'       => 'object',
            'properties' => [
                'id'   => ['type' => 'integer'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a', 'ghost']]],
                'name' => ['type' => 'string'],
            ],
            'required' => ['id'],
        ]));
    }

    /**
     * Test that a required property its schema rejects is kept for the final
     * validation to report.
     *
     * @return void
     */
    public function testRejectedRequiredPropertyIsKept(): void
    {
        self::assertSame(['tags' => [['a' => 'string']]], $this->value([
            'type'       => 'object',
            'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a', 'ghost']]]],
            'required'   => ['tags'],
        ]));
    }

    /**
     * Test that unique items take distinct candidates the items accept, those
     * of a referenced schema included, and a list with too few, or whose items
     * the walk is already inside, is reported, as undocumented when its items
     * are.
     *
     * @return void
     */
    public function testUniqueItemsTakeDistinctCandidates(): void
    {
        $list = ['type' => 'array', 'minItems' => 2, 'uniqueItems' => true];

        self::assertSame(['banned', 'suspended'], $this->value(
            [...$list, 'items' => ['$ref' => '#/components/schemas/Status', 'not' => ['const' => 'active']]],
            ExampleScope::REQUEST,
            ['Status' => ['type' => 'string', 'enum' => ['active', 'banned', 'suspended']]],
        ));
        self::assertEquals(new MissingValue(self::BODY), $this->generate([...$list, 'items' => ['enum' => ['x']]]));
        self::assertEquals(new MissingValue(self::BODY), $this->generate($list));
        self::assertEquals(new MissingValue(self::BODY), $this->generate([...$list, 'items' => false]));
        self::assertEquals(new MissingValue('/components/schemas/Node/properties/children'), $this->generate(
            ['$ref' => '#/components/schemas/Node'],
            ExampleScope::RESPONSE,
            ['Node' => ['type' => 'object', 'properties' => ['children' => [...$list, 'items' => ['$ref' => '#/components/schemas/Node']]], 'required' => ['children']]],
        ));
        self::assertEquals(new MissingValue(self::BODY . '/items', true), $this->generate([...$list, 'items' => ['x-undocumented' => true]]));
    }

    /**
     * Test that unique scalar items take later variants of their type once
     * their own candidates run out.
     *
     * @return void
     */
    public function testUniqueScalarItemsTakeVariantsOfTheirType(): void
    {
        $list = ['type' => 'array', 'uniqueItems' => true];

        self::assertSame(['string', 'string2', 'string3'], $this->value([...$list, 'minItems' => 3, 'items' => ['type' => 'string']]));
        self::assertSame([10, 15], $this->value([...$list, 'minItems' => 2, 'items' => ['type' => 'integer', 'minimum' => 7, 'multipleOf' => 5]]));
        self::assertSame([true, false], $this->value([...$list, 'minItems' => 2, 'items' => ['type' => 'boolean']]));
        self::assertSame([1, 2], $this->value([...$list, 'minItems' => 2, 'items' => ['allOf' => [['type' => 'integer']]]]));
        self::assertSame(['string', 'string2'], $this->value([...$list, 'minItems' => 2, 'items' => new \stdClass]));
        self::assertEquals(new MissingValue(self::BODY), $this->generate([...$list, 'minItems' => PHP_INT_MAX, 'items' => ['type' => 'boolean']]));
    }

    /**
     * Test that a numbered property the generator finds no value for is
     * reported when required.
     *
     * @return void
     */
    public function testNumberedRequiredPropertyWithoutAValueIsReported(): void
    {
        self::assertEquals(
            new MissingValue(self::BODY . '/properties/0'),
            $this->generate(['type' => 'object', 'properties' => ['0' => ['type' => 'string', 'pattern' => '^x$']], 'required' => ['0']]),
        );
    }

    /**
     * Test that a response example holds the required and default properties,
     * else the required ones alone.
     *
     * @return void
     */
    public function testResponseHoldsTheRequiredAndDefaultProperties(): void
    {
        $properties = ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'bio' => ['type' => 'string']];

        self::assertSame(['id' => 1, 'name' => 'string'], $this->value(
            ['type' => 'object', 'properties' => $properties, 'required' => ['id'], 'x-default-fields' => ['id', 'name']],
            ExampleScope::RESPONSE,
        ));
        self::assertSame(['id' => 1], $this->value(['type' => 'object', 'properties' => $properties, 'required' => ['id']], ExampleScope::RESPONSE));
        self::assertSame(['id' => 1, 'name' => 'string'], $this->value(
            ['type' => 'object', 'properties' => $properties, 'x-default-fields' => ['name', 'id']],
            ExampleScope::RESPONSE,
        ));
        self::assertSame(['id' => 1], $this->value(
            ['type' => 'object', 'properties' => $properties, 'required' => ['id'], 'x-default-fields' => ['name'], 'maxProperties' => 1],
            ExampleScope::RESPONSE,
        ));
    }

    /**
     * Test that an empty object encodes as an object.
     *
     * @return void
     */
    public function testEmptyObjectEncodesAsAnObject(): void
    {
        $examples = $this->generator(['type' => 'object'])->generate(self::BODY, ExampleScope::REQUEST);

        self::assertSame('{"default":{"value":{}}}', json_encode($examples, JSON_THROW_ON_ERROR));
    }

    /**
     * Test that an object or list of no properties is an empty object, and a
     * list where it must hold a value.
     *
     * @return void
     */
    public function testObjectOrListWithoutPropertiesIsAnEmptyObject(): void
    {
        $examples = $this->generator(['type' => ['object', 'array']])->generate(self::BODY, ExampleScope::REQUEST);

        self::assertSame('{"default":{"value":{}}}', json_encode($examples, JSON_THROW_ON_ERROR));
        self::assertSame(['string'], $this->value(['type' => ['object', 'array'], 'minItems' => 1, 'minProperties' => 1]));
    }

    /**
     * Test that a request leaves out the fields the branch its values take
     * forbids.
     *
     * @return void
     */
    public function testRequestLeavesOutTheFieldsItsBranchForbids(): void
    {
        self::assertSame(['method' => 'password', 'email' => 'string'], $this->value([
            'type'       => 'object',
            'properties' => ['method' => ['enum' => ['password', 'passkey']], 'email' => ['type' => 'string'], 'challenge' => ['type' => 'string']],
            'required'   => ['method'],
            'allOf'      => [
                $this->condition('password', ['required' => ['email']], ['properties' => ['email' => false]]),
                $this->condition('passkey', ['required' => ['challenge']], ['properties' => ['challenge' => false]]),
            ],
        ]));
    }

    /**
     * Test that the else branch a value takes requires and forbids its fields.
     *
     * @return void
     */
    public function testElseBranchRequiresAndForbidsItsFields(): void
    {
        self::assertSame(['method' => 'passkey', 'code' => 'string'], $this->value([
            'type'       => 'object',
            'properties' => ['method' => ['enum' => ['passkey']], 'email' => ['type' => 'string'], 'code' => ['type' => 'string']],
            'required'   => ['method'],
            ...$this->condition('password', ['properties' => ['code' => false]], ['properties' => ['email' => false], 'required' => ['code']]),
        ], ExampleScope::RESPONSE));
    }

    /**
     * Test that a response adds the fields the branch its values take requires,
     * in their declared order.
     *
     * @return void
     */
    public function testResponseAddsTheFieldsItsBranchRequires(): void
    {
        self::assertSame(['email' => 'string', 'method' => 'password'], $this->value([
            'type'       => 'object',
            'properties' => ['email' => ['type' => 'string'], 'method' => ['enum' => ['password']], 'name' => ['type' => 'string']],
            'required'   => ['method'],
            ...$this->condition('password', ['required' => ['email']], []),
        ], ExampleScope::RESPONSE));
    }

    /**
     * Test that a field the branch requires without a value is reported.
     *
     * @return void
     */
    public function testFieldItsBranchRequiresWithoutAValueIsReported(): void
    {
        $missing = $this->generate([
            'type'       => 'object',
            'properties' => ['method' => ['enum' => ['password']], 'email' => ['type' => 'string', 'pattern' => '^x$']],
            'required'   => ['method'],
            ...$this->condition('password', ['required' => ['email']], []),
        ]);

        self::assertInstanceOf(MissingValue::class, $missing);
        self::assertSame(self::BODY . '/properties/email', $missing->pointer);
    }

    /**
     * Test that a condition its own branch undoes settles on the last set of
     * fields it took.
     *
     * @return void
     */
    public function testConditionItsBranchUndoesSettles(): void
    {
        self::assertSame(['b' => 'string'], $this->value([
            'type'       => 'object',
            'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
            'if'         => ['required' => ['a']],
            'then'       => ['properties' => ['a' => false]],
        ]));
    }

    /**
     * Test that a request leaves out a field the fields it sends prohibit.
     *
     * @return void
     */
    public function testRequestLeavesOutAFieldItsOtherFieldsProhibit(): void
    {
        self::assertSame(['a' => 'string'], $this->value([
            'type'       => 'object',
            'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
            'if'         => ['required' => ['a']],
            'then'       => ['properties' => ['b' => false]],
        ]));
    }

    /**
     * Test that a confirmation repeats the value of the field it confirms,
     * wherever it is declared.
     *
     * @return void
     */
    public function testConfirmationRepeatsTheFieldItConfirms(): void
    {
        self::assertSame(['password_confirmation' => 'secret', 'password' => 'secret'], $this->value([
            'type'       => 'object',
            'properties' => [
                'password_confirmation' => ['type' => 'string', 'x-confirms' => 'password'],
                'password'              => ['type' => 'string', 'examples' => ['secret']],
            ],
        ]));
    }

    /**
     * Test that a confirmation of a field the example leaves out takes its own
     * value.
     *
     * @return void
     */
    public function testConfirmationOfAnAbsentFieldTakesItsOwnValue(): void
    {
        self::assertSame(['pin_repeat' => 'string', 'code' => 'ABC', 'code_repeat' => 'ABC'], $this->value([
            'type'       => 'object',
            'properties' => [
                'pin'         => ['type' => 'string', 'pattern' => '^x$'],
                'pin_repeat'  => ['type' => 'string', 'x-confirms' => 'pin'],
                'code'        => ['type' => 'string', 'examples' => ['ABC']],
                'code_repeat' => ['type' => 'string', 'x-confirms' => 'code'],
            ],
        ]));
    }

    /**
     * Test that a confirmation and the field it confirms share the
     * confirmation's own value when only that value suits both.
     *
     * @return void
     */
    public function testConfirmationSharesTheValueBothFieldsAccept(): void
    {
        self::assertSame(['password' => 'stringxx', 'password_confirmation' => 'stringxx'], $this->value([
            'type'       => 'object',
            'properties' => [
                'password'              => ['type' => 'string'],
                'password_confirmation' => ['type' => 'string', 'minLength' => 8, 'x-confirms' => 'password'],
            ],
            'required' => ['password', 'password_confirmation'],
        ]));
    }

    /**
     * Test that every confirmation of a field repeats the one value the field
     * ends with.
     *
     * @return void
     */
    public function testEveryConfirmationRepeatsTheFieldsFinalValue(): void
    {
        self::assertSame(['p' => 'stringxx', 'c1' => 'stringxx', 'c2' => 'stringxx'], $this->value([
            'type'       => 'object',
            'properties' => [
                'p'  => ['type' => 'string'],
                'c1' => ['type' => 'string', 'x-confirms' => 'p'],
                'c2' => ['type' => 'string', 'minLength' => 8, 'x-confirms' => 'p'],
            ],
            'required' => ['p', 'c1', 'c2'],
        ]));
    }

    /**
     * Test that a confirmation of a confirmation repeats the value its own
     * field ends with.
     *
     * @return void
     */
    public function testChainedConfirmationRepeatsTheValueItsFieldEndsWith(): void
    {
        self::assertSame(['p' => 'secret', 'c1' => 'secret', 'c2' => 'secret'], $this->value([
            'type'       => 'object',
            'properties' => [
                'p'  => ['type' => 'string', 'examples' => ['secret']],
                'c1' => ['type' => 'string', 'pattern' => '^secret$', 'x-confirms' => 'p'],
                'c2' => ['type' => 'string', 'x-confirms' => 'c1'],
            ],
        ]));
    }

    /**
     * Test that a confirmation its field's value does not fit is left for the
     * final validation to reject.
     *
     * @return void
     */
    public function testIncompatibleConfirmationIsLeftForValidation(): void
    {
        self::assertSame(['password' => 'secret', 'password_confirmation' => 'secret'], $this->value([
            'type'       => 'object',
            'properties' => [
                'password'              => ['type' => 'string', 'examples' => ['secret']],
                'password_confirmation' => ['type' => 'integer', 'x-confirms' => 'password'],
            ],
            'required' => ['password', 'password_confirmation'],
        ]));
    }

    /**
     * Test that an object made of a referenced base and its own properties
     * merges both, its presence conjuncts only validating.
     *
     * @return void
     */
    public function testConjunctObjectsMergeTheirProperties(): void
    {
        self::assertSame(['id' => 1, 'extra' => 'string'], $this->value(
            ['allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                ['properties' => ['extra' => ['type' => 'string']], 'required' => ['extra']],
                ['anyOf' => [['required' => ['id']]]],
            ]],
            ExampleScope::RESPONSE,
            ['Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'bio' => ['type' => 'string']], 'required' => ['id']]],
        ));
    }

    /**
     * Test that a property its node and a conjunct both declare takes the
     * node's own schema.
     *
     * @return void
     */
    public function testOwnPropertyWinsOverAConjunctsOfTheSameName(): void
    {
        self::assertSame(['id' => 5], $this->value(
            ['properties' => ['id' => ['type' => 'integer', 'minimum' => 5]], 'allOf' => [['$ref' => '#/components/schemas/Base']]],
            ExampleScope::REQUEST,
            ['Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]],
        ));
    }

    /**
     * Test that a recursive schema ends at null or an empty list, and fails
     * when it cannot.
     *
     * @return void
     */
    public function testRecursionEndsAtNullOrAnEmptyList(): void
    {
        $node = ['type' => 'object', 'properties' => [
            'parent'   => ['anyOf' => [['$ref' => '#/components/schemas/Body'], ['type' => 'null']]],
            'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Body']],
        ], 'required' => ['parent', 'children']];

        self::assertSame(['parent' => null, 'children' => []], $this->value(['$ref' => '#/components/schemas/Node'], ExampleScope::RESPONSE, ['Node' => $node]));

        $missing = $this->generate(
            ['$ref' => '#/components/schemas/Node'],
            ExampleScope::RESPONSE,
            ['Node' => ['type' => 'object', 'properties' => ['self' => ['$ref' => '#/components/schemas/Node']], 'required' => ['self']]],
        );

        self::assertEquals(new MissingValue('/components/schemas/Node'), $missing);
    }

    /**
     * Test that a required value the generator finds none for is reported by
     * its pointer, and an undocumented one as undocumented, while an optional
     * one is left out.
     *
     * @return void
     */
    public function testMissingRequiredValueIsReportedByItsPointer(): void
    {
        $properties = ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'], 'data' => ['x-undocumented' => true]];

        self::assertEquals(new MissingValue(self::BODY . '/properties/code'), $this->generate(['type' => 'object', 'properties' => $properties, 'required' => ['code']]));
        self::assertEquals(new MissingValue(self::BODY . '/properties/data', true), $this->generate(['type' => 'object', 'properties' => $properties, 'required' => ['data']]));
        self::assertSame([], $this->value(['type' => 'object', 'properties' => $properties]));
        self::assertSame(['data' => ['a' => 1]], $this->value(
            ['type' => 'object', 'properties' => ['data' => ['x-undocumented' => true, 'examples' => [['a' => 1]]]], 'required' => ['data']],
        ));
    }

    /**
     * Test that an undocumented item leaves its list without a value.
     *
     * @return void
     */
    public function testUndocumentedItemLeavesItsListWithoutAValue(): void
    {
        self::assertEquals(
            new MissingValue(self::BODY . '/items', true),
            $this->generate(['type' => 'array', 'items' => ['x-undocumented' => true]]),
        );
        self::assertEquals(
            new MissingValue(self::BODY . '/items'),
            $this->generate(['type' => 'array', 'items' => ['type' => 'string', 'enum' => []], 'minItems' => 1]),
        );
    }

    /**
     * Test that the first shape union yields one example per shape, named by
     * title, target title, component name, else position, each name unique and
     * summarised by its label where the name differs from it.
     *
     * @return void
     */
    public function testShapeUnionYieldsOneExamplePerShape(): void
    {
        $examples = $this->generator(
            ['type' => 'object', 'properties' => ['data' => ['oneOf' => [
                ['title' => 'Signed in', 'type' => 'object', 'properties' => ['status' => ['const' => 'signed_in']], 'required' => ['status']],
                ['$ref' => '#/components/schemas/Pending'],
                ['$ref' => '#/components/schemas/Challenge'],
                ['type' => 'object', 'properties' => ['status' => ['const' => 'locked']], 'required' => ['status']],
                ['title' => 'Signed in', 'type' => 'object', 'properties' => ['status' => ['const' => 'refreshed']], 'required' => ['status']],
                ['type' => 'null'],
            ]]], 'required' => ['data']],
            [
                'Pending'   => ['title' => 'Awaiting a code', 'type' => 'object', 'properties' => ['status' => ['const' => 'pending']], 'required' => ['status']],
                'Challenge' => ['type' => 'object', 'properties' => ['status' => ['const' => 'challenge']], 'required' => ['status']],
            ],
        )->generate(self::BODY, ExampleScope::RESPONSE);

        self::assertIsArray($examples);
        self::assertSame([
            'SignedIn'      => ['data' => ['status' => 'signed_in']],
            'AwaitingACode' => ['data' => ['status' => 'pending']],
            'Challenge'     => ['data' => ['status' => 'challenge']],
            'Alternative4'  => ['data' => ['status' => 'locked']],
            'SignedIn2'     => ['data' => ['status' => 'refreshed']],
        ], $this->values($examples));
        self::assertSame(
            ['SignedIn' => 'Signed in', 'AwaitingACode' => 'Awaiting a code', 'Challenge' => null, 'Alternative4' => 'Alternative 4', 'SignedIn2' => 'Signed in 2'],
            array_map(static fn (array $example): ?string => $example['summary'] ?? null, $examples),
        );
    }

    /**
     * Test that a union on an object merges each shape into the object around
     * it, the held shape for the first union and the first non-null shape for
     * any other.
     *
     * @return void
     */
    public function testUnionOnAnObjectMergesItsShapeIntoTheObject(): void
    {
        $examples = $this->generate(
            ['type' => 'object', 'properties' => [
                'data' => ['allOf' => [['$ref' => '#/components/schemas/Base'], ['oneOf' => [['$ref' => '#/components/schemas/A'], ['$ref' => '#/components/schemas/B']]]]],
                'meta' => [
                    'type'       => 'object',
                    'properties' => ['v' => ['type' => 'integer']],
                    'required'   => ['v'],
                    'anyOf'      => [['type' => 'null'], ['$ref' => '#/components/schemas/C']],
                ],
            ], 'required' => ['data', 'meta']],
            ExampleScope::RESPONSE,
            [
                'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                'A'    => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
                'B'    => ['type' => 'object', 'properties' => ['b' => ['type' => 'boolean']], 'required' => ['b']],
                'C'    => ['type' => 'object', 'properties' => ['c' => ['type' => 'string']], 'required' => ['c']],
            ],
        );

        self::assertSame([
            'A' => ['data' => ['id' => 1, 'a' => 'string'], 'meta' => ['v' => 1, 'c' => 'string']],
            'B' => ['data' => ['id' => 1, 'b' => true], 'meta' => ['v' => 1, 'c' => 'string']],
        ], $examples);
        self::assertSame(
            ['SignedIn' => ['id' => 1, 'token' => 'string'], 'Alternative2' => ['id' => 1]],
            $this->generate(['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'oneOf' => [
                ['title' => 'Signed in', 'properties' => ['token' => ['type' => 'string']], 'required' => ['token']],
                ['type' => 'object', 'not' => ['required' => ['token']]],
            ]], ExampleScope::RESPONSE),
        );
    }

    /**
     * Test that a boolean union alternative adds nothing to its object while a
     * later conjunct's union still merges its shape in.
     *
     * @return void
     */
    public function testBooleanAlternativeAddsNothingToItsObject(): void
    {
        self::assertSame(
            ['id' => 1, 'c' => 'string'],
            $this->value(
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'anyOf' => [true], 'allOf' => [
                    ['anyOf' => [['$ref' => '#/components/schemas/C']]],
                ]],
                ExampleScope::RESPONSE,
                ['C' => ['type' => 'object', 'properties' => ['c' => ['type' => 'string']], 'required' => ['c']]],
            ),
        );
    }

    /**
     * Test that both pagination shapes of an index each get an example from
     * their own shape.
     *
     * @return void
     */
    public function testEachPaginationShapeGetsItsOwnExample(): void
    {
        $examples = $this->generate(['anyOf' => [
            [
                'title'      => 'Length-aware page',
                'type'       => 'object',
                'properties' => ['meta' => ['type' => 'object', 'properties' => ['total' => ['type' => 'integer']], 'required' => ['total']]],
                'required'   => ['meta'],
            ],
            ['title' => 'Cursor page', 'type' => 'object', 'properties' => ['meta' => ['type' => 'object']], 'required' => ['meta']],
        ]], ExampleScope::RESPONSE);

        self::assertSame(['LengthAwarePage' => ['meta' => ['total' => 1]], 'CursorPage' => ['meta' => []]], $examples);
    }

    /**
     * Test that a shape union is found through references, conjuncts and items
     * but not through an optional property.
     *
     * @return void
     */
    public function testShapeUnionIsFoundDepthFirstThroughRequiredValues(): void
    {
        $union = ['oneOf' => [['type' => 'integer'], ['type' => 'boolean']]];

        self::assertSame(['Alternative1' => [[1]], 'Alternative2' => [[true]]], $this->generate(
            ['$ref' => '#/components/schemas/List'],
            ExampleScope::RESPONSE,
            ['List' => ['allOf' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => $union]]]]],
        ));
        self::assertSame(['default' => ['id' => 1]], $this->generate(
            ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'kind' => $union], 'required' => ['id']],
            ExampleScope::RESPONSE,
        ));
    }

    /**
     * Test that presence and nullable unions are not shapes, and give one
     * example.
     *
     * @return void
     */
    public function testPresenceAndNullableUnionsGiveOneExample(): void
    {
        self::assertSame(['default' => ['a' => 'string']], $this->generate(
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'anyOf' => [['required' => ['a']], ['required' => ['b']]]],
        ));
        self::assertSame(['default' => 'active'], $this->generate(
            ['anyOf' => [['$ref' => '#/components/schemas/Status'], ['type' => 'null']]],
            ExampleScope::RESPONSE,
            ['Status' => ['type' => 'string', 'enum' => ['active', 'banned']]],
        ));
    }

    /**
     * Test that a shape no alternative's value tells apart is left for the
     * final validation to reject.
     *
     * @return void
     */
    public function testAmbiguousShapeIsLeftForValidation(): void
    {
        self::assertSame(
            ['Alternative1' => 'string', 'Alternative2' => 'string'],
            $this->generate(['oneOf' => [['type' => 'string'], ['type' => 'string', 'minLength' => 1]]]),
        );
    }

    /**
     * Test that a shape without a value leaves the body without one, on an
     * object too.
     *
     * @return void
     */
    public function testShapeWithoutAValueLeavesTheBodyWithoutOne(): void
    {
        self::assertEquals(
            new MissingValue(self::BODY . '/oneOf/1', true),
            $this->generate(['oneOf' => [['type' => 'integer'], ['type' => 'object', 'x-undocumented' => true]]]),
        );
        self::assertEquals(
            new MissingValue(self::BODY . '/oneOf/1', true),
            $this->generate(['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'oneOf' => [
                ['properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
                ['type' => 'object', 'x-undocumented' => true, 'not' => ['required' => ['a']]],
            ]]),
        );
    }

    /**
     * Test that a component takes the value a response referencing it holds,
     * its reference to itself cut short as in the response.
     *
     * @return void
     */
    public function testComponentTakesTheValueAResponseReferencingItHolds(): void
    {
        $generator = $this->generator(
            ['type' => 'object', 'properties' => ['data' => ['$ref' => self::NODE]], 'required' => ['data']],
            ['Node' => ['type' => 'object', 'properties' => [
                'id'      => ['type' => 'integer'],
                'manager' => ['anyOf' => [['$ref' => self::NODE], ['type' => 'null']]],
            ], 'required' => ['id'], 'x-default-fields' => ['manager']]],
        );

        $component = $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::RESPONSE));

        self::assertSame(['id' => 1, 'manager' => null], $component);
        self::assertSame(['default' => ['data' => $component]], $this->values($generator->generate(self::BODY, ExampleScope::RESPONSE)));
    }

    /**
     * Test that a component is generated as a response after a request body,
     * leaving out its optional fields that are not default.
     *
     * @return void
     */
    public function testComponentIsGeneratedAsAResponseAfterARequest(): void
    {
        $node      = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'nickname' => ['type' => 'string']], 'required' => ['id']];
        $generator = $this->generator(['$ref' => self::NODE], ['Node' => $node]);

        self::assertSame(['default' => ['id' => 1, 'nickname' => 'string']], $this->values($generator->generate(self::BODY, ExampleScope::REQUEST)));
        self::assertSame(['id' => 1], $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::RESPONSE)));
    }

    /**
     * Test that a component takes its first shape, not the shape the body
     * generated before it last held.
     *
     * @return void
     */
    public function testComponentIgnoresTheShapeTheLastBodyHeld(): void
    {
        $generator = $this->generator(
            ['type' => 'object', 'properties' => ['data' => ['$ref' => self::NODE]], 'required' => ['data']],
            ['Node' => ['type' => 'object', 'properties' => ['kind' => ['oneOf' => [['const' => 'a'], ['const' => 'b']]]], 'required' => ['kind']]],
        );

        self::assertSame(
            ['Alternative1' => ['data' => ['kind' => 'a']], 'Alternative2' => ['data' => ['kind' => 'b']]],
            $this->values($generator->generate(self::BODY, ExampleScope::RESPONSE)),
        );
        self::assertSame(['kind' => 'a'], $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::RESPONSE)));
    }

    /**
     * Provide parameter schemas, the components they reference and the value
     * each generates.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, mixed}>
     */
    public static function parameterProvider(): iterable
    {
        yield 'listed example before the enum' => [['type' => 'string', 'enum' => ['draft', 'published'], 'examples' => ['published']], [], 'published'];
        yield 'enum reference' => [['$ref' => self::NODE], ['Node' => ['type' => 'string', 'enum' => ['low', 'high']]], 'low'];
        yield 'uuid' => [['type' => 'string', 'format' => 'uuid'], [], '123e4567-e89b-42d3-a456-426614174000'];
        yield 'ulid' => [['type' => 'string', 'format' => 'ulid', 'pattern' => '^[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$'], [], '01ARZ3NDEKTSV4RRFFQ69G5FA0'];
        yield 'non-negative integer' => [['type' => 'integer', 'minimum' => 0], [], 1];
        yield 'string' => [['type' => 'string'], [], 'string'];
        yield 'unsatisfiable pattern' => [['type' => 'string', 'pattern' => '^[A-Z]{3}$'], [], new MissingValue(self::BODY)];
        yield 'unknown format with a pattern' => [['type' => 'string', 'format' => 'duration', 'pattern' => '^P'], [], new MissingValue(self::BODY)];
    }

    /**
     * Test that a parameter takes the first value its schema yields, else
     * reports its schema.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $components
     * @param  mixed  $expected
     * @return void
     */
    #[DataProvider('parameterProvider')]
    public function testParameterTakesItsSchemasFirstValue(array $schema, array $components, mixed $expected): void
    {
        self::assertEquals($expected, $this->generator($schema, $components)->example(self::BODY, ExampleScope::REQUEST));
    }

    /**
     * Test that a parameter is generated as a request sends it, not held to the
     * shape a body generated before it last held.
     *
     * @return void
     */
    public function testParameterIsGeneratedFreshAfterABody(): void
    {
        $node      = ['type' => 'object', 'properties' => ['kind' => ['oneOf' => [['const' => 'a'], ['const' => 'b']]], 'note' => ['type' => 'string']], 'required' => ['kind']];
        $generator = $this->generator(['type' => 'object', 'properties' => ['data' => ['$ref' => self::NODE]], 'required' => ['data']], ['Node' => $node]);

        self::assertSame(
            ['Alternative1' => ['data' => ['kind' => 'a']], 'Alternative2' => ['data' => ['kind' => 'b']]],
            $this->values($generator->generate(self::BODY, ExampleScope::RESPONSE)),
        );
        self::assertSame(['kind' => 'a', 'note' => 'string'], $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::REQUEST)));
    }

    /**
     * Test that a component at a later ordinal varies its own scalars by it,
     * keeping its booleans, its listed values and a nested list's, a value its
     * bounds refuse falling back to the first.
     *
     * @return void
     */
    public function testComponentVariesItsOwnScalarsByItsOrdinal(): void
    {
        $properties = [
            'id'     => ['type' => 'integer'],
            'name'   => ['type' => 'string'],
            'key'    => ['type' => 'string', 'format' => 'uuid'],
            'code'   => ['type' => 'string', 'format' => 'ulid'],
            'status' => ['type' => 'string', 'enum' => ['active', 'banned']],
            'label'  => ['type' => 'string', 'examples' => ['Ada']],
            'rank'   => ['type' => 'integer', 'maximum' => 2],
            'active' => ['type' => 'boolean'],
            'flags'  => ['type' => 'array', 'items' => ['type' => 'boolean'], 'minItems' => 2, 'uniqueItems' => true],
            'after'  => ['type' => 'integer'],
        ];

        $generator = $this->generator(['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)]);
        $record    = static fn (int $number): array => [
            'id'     => $number,
            'name'   => 'string' . $number,
            'key'    => '123e4567-e89b-42d3-a456-42661417400' . ($number - 1),
            'code'   => '01ARZ3NDEKTSV4RRFFQ69G5FA' . ($number - 1),
            'status' => 'active',
            'label'  => 'Ada',
            'rank'   => 1,
            'active' => true,
            'flags'  => [true, false],
            'after'  => $number,
        ];

        $page = static fn (int $ordinal): mixed => $generator->example(self::BODY, ExampleScope::RESPONSE, $ordinal);

        self::assertSame([$record(3), $record(4)], [$this->decoded($page(2)), $this->decoded($page(3))]);
    }

    /**
     * Test that a value generated after a component at a later ordinal is at
     * the first ordinal again, whether the component had a value, had none or
     * failed.
     *
     * @return void
     */
    public function testComponentLeavesLaterValuesAtTheFirstOrdinal(): void
    {
        $schema     = ['type' => 'object', 'properties' => ['data' => ['$ref' => self::NODE], 'name' => ['type' => 'string']]];
        $components = [
            'Node'   => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'Code'   => ['type' => 'string', 'pattern' => '^x$'],
            'Broken' => ['type' => 'string', 'pattern' => '['],
        ];
        $generator = $this->generator($schema, $components);
        $fresh     = $this->generator($schema, $components);
        $expected  = $this->values($fresh->generate(self::BODY, ExampleScope::REQUEST));

        self::assertEquals(new MissingValue('/components/schemas/Code'), $generator->example('/components/schemas/Code', ExampleScope::RESPONSE, 2));
        self::assertSame($expected, $this->values($generator->generate(self::BODY, ExampleScope::REQUEST)));

        try {
            $generator->example('/components/schemas/Broken', ExampleScope::RESPONSE, 2);
            self::fail('A component its schema cannot be checked against must fail.');
        } catch (\Throwable $exception) {
            self::assertInstanceOf(InvalidKeywordException::class, $exception);
        }

        self::assertSame($expected, $this->values($generator->generate(self::BODY, ExampleScope::REQUEST)));
        self::assertSame(['id' => 3], $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::RESPONSE, 2)));

        $unvaried = $this->decoded($fresh->example(self::NODE_POINTER, ExampleScope::RESPONSE));

        self::assertSame($unvaried, $this->decoded($generator->example(self::NODE_POINTER, ExampleScope::RESPONSE)));
    }

    /**
     * Test that a required property the object does not declare takes the value
     * of its additional properties, and a declared one its own.
     *
     * @return void
     */
    public function testRequiredPropertyTakesTheAdditionalPropertiesValue(): void
    {
        $schema = [
            'type'                 => 'object',
            'properties'           => ['size' => ['type' => 'integer', 'examples' => [3]]],
            'additionalProperties' => ['type' => 'string', 'examples' => ['Hello']],
            'required'             => ['en', 'size'],
        ];

        $examples = $this->generator($schema)->generate('/components/schemas/Body', ExampleScope::REQUEST);

        foreach ((array) $this->values($examples) as $value) {
            self::assertEquals(['size' => 3, 'en' => 'Hello'], $value);
        }

        self::assertNotInstanceOf(MissingValue::class, $examples);
    }

    /**
     * Build a condition on the method field holding a value.
     *
     * @param  string  $method
     * @param  array<string, mixed>  $then
     * @param  array<string, mixed>  $else
     * @return array<string, mixed>
     */
    private function condition(string $method, array $then, array $else): array
    {
        return array_filter([
            'if'   => ['properties' => ['method' => ['const' => $method]], 'required' => ['method']],
            'then' => $then,
            'else' => $else,
        ], static fn (array $schema): bool => $schema !== []);
    }

    /**
     * Generate the default example of a body schema.
     *
     * @param  array<string, mixed>  $schema
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope  $scope
     * @param  array<string, mixed>  $components
     * @return mixed
     */
    private function value(array $schema, ExampleScope $scope = ExampleScope::REQUEST, array $components = []): mixed
    {
        $examples = $this->generate($schema, $scope, $components);

        self::assertIsArray($examples);

        return $examples['default'];
    }

    /**
     * Generate the example values of a body schema by name, decoded as written.
     *
     * @param  array<string, mixed>  $schema
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope  $scope
     * @param  array<string, mixed>  $components
     * @return mixed
     */
    private function generate(array $schema, ExampleScope $scope = ExampleScope::REQUEST, array $components = []): mixed
    {
        return $this->values($this->generator($schema, $components)->generate(self::BODY, $scope));
    }

    /**
     * Read the value of each generated example by name, decoded as written.
     *
     * @param  array<string, array{summary?: string, value: mixed}>|\SineMacula\ApiToolkit\OpenApi\Examples\MissingValue  $examples
     * @return mixed
     */
    private function values(array|MissingValue $examples): mixed
    {
        return $examples instanceof MissingValue ? $examples : $this->decoded(array_map(static fn (array $example): mixed => $example['value'], $examples));
    }

    /**
     * Decode a generated value as written.
     *
     * @param  mixed  $value
     * @return mixed
     */
    private function decoded(mixed $value): mixed
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Build a generator over a document holding the body schema.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $components
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator
     */
    private function generator(array $schema, array $components = []): ExampleGenerator
    {
        return new ExampleGenerator(SchemaDocument::of(['components' => ['schemas' => ['Body' => $schema, ...$components]]]));
    }
}
