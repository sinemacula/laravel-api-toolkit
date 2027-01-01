<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\File;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator as SchemaValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesRuleSchema;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaObjectNormaliser;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use Tests\Fixtures\Enums\Escaped;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\Punctuation;
use Tests\Fixtures\Enums\SerialisedStatus;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\OpenApi\ArticleRequestInput;
use Tests\Fixtures\OpenApi\HttpsUrl;
use Tests\TestCase;

/**
 * Tests for the rules-to-schema translator.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RulesToSchemaTranslator::class)]
final class RulesToSchemaTranslatorTest extends TestCase
{
    /**
     * Test that the representative rules source translates in full.
     *
     * @return void
     */
    public function testRepresentativeRulesTranslateToFullObjectSchema(): void
    {
        $schema = $this->translator()->translate(ArticleRequestInput::rules(), self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'title'                 => ['type' => 'string', 'maxLength' => 255],
                'summary'               => ['type' => ['string', 'null']],
                'tags'                  => ['type' => 'array', 'items' => ['type' => 'string']],
                'status'                => ['$ref' => '#/components/schemas/UserStatus'],
                'platform'              => ['anyOf' => [['$ref' => '#/components/schemas/Platform'], ['type' => 'null']]],
                'visibility'            => ['type' => 'string', 'enum' => ['draft', 'published']],
                'level'                 => ['type' => 'integer', 'enum' => [1, 2, 3]],
                'rank'                  => ['$ref' => '#/components/schemas/UserLevel', 'enum' => [2, 3]],
                'standing'              => ['anyOf' => [['$ref' => '#/components/schemas/UserStatus', 'enum' => ['active', 'banned']], ['type' => 'null']]],
                'retired'               => ['$ref' => '#/components/schemas/UserStatus', 'enum' => []],
                'email'                 => ['type' => 'string', 'format' => 'email'],
                'password'              => ['type' => 'string', 'minLength' => 8],
                'password_confirmation' => ['type' => 'string', 'x-confirms' => 'password'],
            ],
            'required' => ['title', 'email', 'password', 'password_confirmation'],
        ], $schema);
    }

    /**
     * Test that a narrowed pure enum field references its component beside the
     * names it accepts.
     *
     * @return void
     */
    public function testNarrowedPureEnumFieldListsOnlyTheNamesItAccepts(): void
    {
        $schema = $this->translator()->translate(['platform' => [(new PureEnum(Platform::class))->except(Platform::WEB)]], self::class);

        self::assertSame(['$ref' => '#/components/schemas/Platform', 'enum' => ['mobile_app', 'desktop']], $schema['properties']['platform']);
    }

    /**
     * Provide narrowed Enum rules over string- and int-backed enums.
     *
     * @return iterable<string, array{0: \Illuminate\Validation\Rules\Enum, 1: class-string<\BackedEnum>}>
     */
    public static function narrowedEnumRules(): iterable
    {
        yield 'string-backed only' => [Rule::enum(UserStatus::class)->only([UserStatus::BANNED, UserStatus::INACTIVE]), UserStatus::class];
        yield 'string-backed except' => [Rule::enum(UserStatus::class)->except(UserStatus::ACTIVE), UserStatus::class];
        yield 'int-backed only' => [Rule::enum(UserLevel::class)->only(UserLevel::SILVER), UserLevel::class];
        yield 'int-backed except' => [Rule::enum(Magnitude::class)->except(Magnitude::ONE), Magnitude::class];
        yield 'only and except' => [Rule::enum(UserLevel::class)->only([UserLevel::BRONZE, UserLevel::GOLD])->except(UserLevel::GOLD), UserLevel::class];
        yield 'commas and quotes' => [Rule::enum(Punctuation::class)->except(Punctuation::PLAIN), Punctuation::class];
        yield 'trailing backslash' => [Rule::enum(Escaped::class)->only(Escaped::TRAILING), Escaped::class];
        yield 'serialised enum' => [Rule::enum(SerialisedStatus::class)->only(SerialisedStatus::ACTIVE), SerialisedStatus::class];
    }

    /**
     * Test that a narrowed Enum references its component beside exactly the
     * values it accepts.
     *
     * @param  \Illuminate\Validation\Rules\Enum  $rule
     * @param  class-string<\BackedEnum>  $enum
     * @return void
     */
    #[DataProvider('narrowedEnumRules')]
    public function testNarrowedEnumFieldListsExactlyTheValuesTheValidatorAccepts(Enum $rule, string $enum): void
    {
        $schema = $this->translator()->translate(['f' => [$rule]], self::class)['properties']['f'];

        $accepted = array_values(array_filter(
            array_column($enum::cases(), 'value'),
            static fn (int|string $value): bool => Validator::make(['f' => $value], ['f' => [$rule]])->passes(),
        ));

        self::assertNotSame([], $accepted);
        self::assertIsArray($schema);
        self::assertSame(['$ref' => '#/components/schemas/' . class_basename($enum), 'enum' => $accepted], $schema);
    }

    /**
     * Test that a narrowed int Enum on a string field lists strings.
     *
     * @return void
     */
    public function testNarrowedIntBackedEnumOnAStringFieldListsStrings(): void
    {
        $rules  = ['level' => ['string', Rule::enum(UserLevel::class)->only(UserLevel::SILVER)]];
        $schema = $this->translator()->translate($rules, self::class)['properties']['level'];

        self::assertTrue(Validator::make(['level' => '2'], $rules)->passes());
        self::assertFalse(Validator::make(['level' => 2], $rules)->passes());
        self::assertSame(['type' => 'string', 'enum' => ['2']], $schema);
    }

    /**
     * Test that an Enum narrowed to no case documents an empty enum.
     *
     * @return void
     */
    public function testEnumFieldNarrowedToNoCaseAcceptsNothing(): void
    {
        $rule   = Rule::enum(UserLevel::class)->except(UserLevel::cases());
        $schema = $this->translator()->translate([
            'level'    => [$rule],
            'optional' => ['nullable', $rule],
            'platform' => [(new PureEnum(Platform::class))->except(Platform::cases())],
        ], self::class)['properties'];

        foreach (UserLevel::cases() as $case) {
            self::assertFalse(Validator::make(['level' => $case->value], ['level' => [$rule]])->passes());
        }

        self::assertSame(['$ref' => '#/components/schemas/UserLevel', 'enum' => []], $schema['level']);
        self::assertSame(['anyOf' => [['$ref' => '#/components/schemas/UserLevel', 'enum' => []], ['type' => 'null']]], $schema['optional']);
        self::assertSame(['$ref' => '#/components/schemas/Platform', 'enum' => []], $schema['platform']);
    }

    /**
     * Test that a value condition on a nullable narrowed enum matches the
     * values its reference lists.
     *
     * @return void
     */
    public function testValueConditionOnANullableNarrowedEnumMatchesItsListedValues(): void
    {
        $schema = $this->translator()->translate([
            'rank'   => ['nullable', Rule::enum(UserLevel::class)->only([UserLevel::SILVER, UserLevel::GOLD])],
            'reason' => ['required_if:rank,2', 'string'],
        ], self::class);

        self::assertSame(['properties' => ['rank' => ['const' => 2]], 'required' => ['rank']], $schema['if']);
        self::assertSame(['required' => ['reason']], $schema['then']);
    }

    /**
     * Test that the confirmation of a narrowed int-backed enum is an integer,
     * unconstrained while the field is absent.
     *
     * @return void
     */
    public function testConfirmationOfANarrowedIntBackedEnumIsAnInteger(): void
    {
        $rules  = ['rank' => ['confirmed', Rule::enum(UserLevel::class)->only([UserLevel::SILVER, UserLevel::GOLD])]];
        $schema = $this->translator()->translate($rules, self::class);

        self::assertSame(['type' => 'integer', 'x-confirms' => 'rank'], $schema['properties']['rank_confirmation']);
        self::assertTrue(Validator::make(['rank' => 2, 'rank_confirmation' => 2], $rules)->passes());
        self::assertTrue(Validator::make(['rank_confirmation' => 99], $rules)->passes());
        self::assertTrue($this->isAcceptedBySchema($schema, ['rank_confirmation' => 99]));
    }

    /**
     * Test that a string rule on a whole int-backed enum lists each value as
     * the string the validator accepts.
     *
     * @return void
     */
    public function testStringRuleOnAWholeIntBackedEnumListsItsValuesAsStrings(): void
    {
        $rules  = ['level' => ['string', Rule::enum(UserLevel::class)]];
        $schema = $this->translator()->translate($rules, self::class);

        self::assertSame(['type' => 'string', 'enum' => ['1', '2', '3']], $schema['properties']['level']);

        foreach (UserLevel::cases() as $case) {
            self::assertTrue(Validator::make(['level' => (string) $case->value], $rules)->passes());
            self::assertTrue($this->isAcceptedBySchema($schema, ['level' => (string) $case->value]));
            self::assertFalse(Validator::make(['level' => $case->value], $rules)->passes());
            self::assertFalse($this->isAcceptedBySchema($schema, ['level' => $case->value]));
        }
    }

    /**
     * Test that an integer rule on a pure enum documents a field accepting
     * nothing, as the validator refuses every name.
     *
     * @return void
     */
    public function testIntegerRuleOnAPureEnumAcceptsNothing(): void
    {
        $rules  = ['platform' => ['integer', new PureEnum(Platform::class)]];
        $schema = $this->translator()->translate($rules, self::class);

        self::assertSame(['type' => 'integer', 'enum' => []], $schema['properties']['platform']);

        foreach (['web', 'mobile_app', 'desktop', 1] as $value) {
            self::assertFalse(Validator::make(['platform' => $value], $rules)->passes());
        }
    }

    /**
     * Test that a boolean rule on a whole int-backed enum lists beside its
     * reference only the values the validator accepts.
     *
     * @return void
     */
    public function testBooleanRuleOnAWholeIntBackedEnumListsTheValuesItAccepts(): void
    {
        $rules  = ['flag' => ['boolean', Rule::enum(Magnitude::class)]];
        $schema = $this->translator()->translate($rules, self::class);

        self::assertSame(['$ref' => '#/components/schemas/Magnitude', 'enum' => [0, 1]], $schema['properties']['flag']);
        self::assertTrue(Validator::make(['flag' => 0], $rules)->passes());
        self::assertTrue(Validator::make(['flag' => 1], $rules)->passes());
        self::assertFalse(Validator::make(['flag' => -3], $rules)->passes());
    }

    /**
     * Test that a value condition on a string-ruled int-backed enum matches the
     * string form it lists.
     *
     * @return void
     */
    public function testValueConditionOnAStringRuledIntBackedEnumMatchesItsStringForm(): void
    {
        $schema = $this->translator()->translate([
            'level'  => ['nullable', 'string', Rule::enum(UserLevel::class)],
            'reason' => ['required_if:level,2', 'string'],
        ], self::class);

        self::assertSame(['properties' => ['level' => ['const' => '2']], 'required' => ['level']], $schema['if']);
        self::assertSame(['required' => ['reason']], $schema['then']);
    }

    /**
     * Test that the confirmation of a string-ruled int-backed enum is a string.
     *
     * @return void
     */
    public function testConfirmationOfAStringRuledIntBackedEnumIsAString(): void
    {
        $schema = $this->translator()->translate(['level' => ['string', 'confirmed', Rule::enum(UserLevel::class)]], self::class);

        self::assertSame(['type' => 'string', 'x-confirms' => 'level'], $schema['properties']['level_confirmation']);
    }

    /**
     * Test that a rule object's schema merges into a string-ruled int-backed
     * enum, which lists its values inline rather than referencing the enum.
     *
     * @return void
     */
    public function testRuleSchemaMergesIntoAStringRuledIntBackedEnum(): void
    {
        self::assertSame(
            ['type' => 'string', 'enum' => ['1', '2', '3'], 'format' => 'uri', 'pattern' => '^https://'],
            $this->translator()->translate(['level' => ['string', Rule::enum(UserLevel::class), new HttpsUrl]], self::class)['properties']['level'],
        );
    }

    /**
     * Test that the pipe-string and array rule forms translate identically.
     *
     * @return void
     */
    public function testPipeAndArrayFormsAgree(): void
    {
        $translator = $this->translator();

        self::assertSame(
            $translator->translate(['f' => 'required|string'], self::class),
            $translator->translate(['f' => ['required', 'string']], self::class),
        );
    }

    /**
     * Test that a regex alternation exports its whole pattern.
     *
     * @return void
     */
    public function testRegexArrayElementWithAlternationKeepsItsPattern(): void
    {
        $schema = $this->translator()->translate(['f' => ['required', 'string', 'regex:/^(a|b)$/']], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => ['f' => ['type' => 'string', 'pattern' => '^(a|b)$']],
            'required'   => ['f'],
        ], $schema);
    }

    /**
     * Test that an In object matches the equivalent value-list string.
     *
     * @return void
     */
    public function testInObjectAndValueListStringAgree(): void
    {
        $translator = $this->translator();
        $schema     = $translator->translate(['f' => [Rule::in(['a', 'b'])]], self::class);

        self::assertSame(['type' => 'object', 'properties' => ['f' => ['enum' => ['a', 'b']]]], $schema);
        self::assertSame($translator->translate(['f' => 'in:a,b'], self::class), $schema);
    }

    /**
     * Test that awkward values round-trip through both In forms.
     *
     * @return void
     */
    public function testInValuesWithCommasAndQuotesRoundTrip(): void
    {
        $translator = $this->translator();
        $values     = ['a,b', 'say "hi"'];
        $expected   = ['type' => 'object', 'properties' => ['f' => ['type' => 'string', 'enum' => $values]]];

        self::assertSame($expected, $translator->translate(['f' => ['string', Rule::in($values)]], self::class));
        self::assertSame($expected, $translator->translate(['f' => ['string', 'in:"a,b","say ""hi"""']], self::class));
    }

    /**
     * Test that an In of string-backed cases exports strings.
     *
     * @return void
     */
    public function testInObjectFromStringBackedEnumCasesExportsTheirValues(): void
    {
        $schema = $this->translator()->translate(['f' => ['string', Rule::in(array_column(UserStatus::cases(), 'value'))]], self::class);

        self::assertSame(['type' => 'string', 'enum' => ['active', 'inactive', 'banned']], $schema['properties']['f']);
    }

    /**
     * Test that an In of int-backed cases on an integer field exports ints.
     *
     * @return void
     */
    public function testInObjectFromIntBackedEnumCasesExportsIntegers(): void
    {
        $schema = $this->translator()->translate(['f' => ['integer', Rule::in(array_column(UserLevel::cases(), 'value'))]], self::class);

        self::assertSame(['type' => 'integer', 'enum' => [1, 2, 3]], $schema['properties']['f']);
    }

    /**
     * Test that an In on an array constrains items beside a required child.
     *
     * @return void
     */
    public function testInObjectOnArrayFieldConstrainsItsItems(): void
    {
        $schema = $this->translator()->translate([
            'tags'   => ['array', Rule::in(['a', 'b'])],
            'tags.*' => ['string', Rule::in(['b', 'c'])],
        ], self::class);

        self::assertSame([
            'type'  => 'array',
            'items' => ['allOf' => [['enum' => ['a', 'b']], ['type' => 'string', 'enum' => ['b', 'c']]]],
        ], $schema['properties']['tags']);
    }

    /**
     * Test that numeric array values stay satisfiable for integer items.
     *
     * @return void
     */
    public function testNumericInObjectOnArrayFieldAdmitsTypedItems(): void
    {
        $schema = $this->translator()->translate(['ids' => ['array', Rule::in([1, 2])], 'ids.*' => 'integer'], self::class);

        self::assertSame([
            'type'  => 'array',
            'items' => ['allOf' => [['enum' => ['1', 1, '2', 2]], ['type' => 'integer']]],
        ], $schema['properties']['ids']);
    }

    /**
     * Test that a NotIn rule excludes its values beside other rules.
     *
     * @return void
     */
    public function testNotInObjectExcludesItsValues(): void
    {
        $schema = $this->translator()->translate(['f' => ['string', Rule::notIn(['a'])]], self::class);

        self::assertSame(['type' => 'string', 'not' => ['enum' => ['a']]], $schema['properties']['f']);
    }

    /**
     * Test that fluent and parameterised rule objects translate like their
     * strings.
     *
     * @return void
     */
    public function testRuleObjectsTranslateLikeTheirStrings(): void
    {
        $schema = $this->translator()->translate([
            'count'  => ['required', Rule::numeric()->integer()->min(1)->max(10)],
            'upload' => [File::types(['pdf'])->max(2048)],
            'a'      => 'string',
            'b'      => [Rule::requiredWith('a'), 'string'],
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'count'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'upload' => ['type' => 'string', 'format' => 'binary'],
                'a'      => ['type' => 'string'],
                'b'      => ['type' => 'string'],
            ],
            'required'          => ['count'],
            'dependentRequired' => ['a' => ['b']],
        ], $schema);
    }

    /**
     * Provide item rules with whether the array's items must be unique.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function distinctItemsProvider(): iterable
    {
        yield from [
            'string items'     => [['tags' => 'array', 'tags.*' => 'string|distinct'], true],
            'ignoring case'    => [['tags' => 'array', 'tags.*' => 'string|distinct:ignore_case'], true],
            'integer items'    => [['tags.*' => 'integer|distinct'], true],
            'number items'     => [['tags.*' => 'numeric|distinct'], true],
            'boolean items'    => [['tags.*' => 'boolean|distinct'], true],
            'enum items'       => [['tags.*' => [Rule::enum(UserStatus::class), 'distinct']], true],
            'strict items'     => [['tags.*' => 'integer|distinct:strict'], false],
            'strict and case'  => [['tags.*' => 'string|distinct:ignore_case,strict'], false],
            'colon in option'  => [['tags.*' => 'integer|distinct:strict:x'], true],
            'own rules'        => [['tags' => 'array|distinct', 'tags.*' => 'string'], false],
            'untyped items'    => [['tags.*' => 'distinct'], false],
            'nullable items'   => [['tags.*' => 'nullable|string|distinct'], false],
            'nullable enum'    => [['tags.*' => ['nullable', Rule::enum(UserStatus::class), 'distinct']], false],
            'array items'      => [['tags.*' => 'array|distinct'], false],
            'prohibited items' => [['tags.*' => 'prohibited|distinct'], false],
            'not distinct'     => [['tags.*' => 'string|distinctly'], false],
        ];
    }

    /**
     * Test that only distinct scalar items export uniqueItems.
     *
     * @param  array<string, mixed>  $rules
     * @param  bool  $unique
     * @return void
     */
    #[DataProvider('distinctItemsProvider')]
    public function testDistinctScalarItemsAreUnique(array $rules, bool $unique): void
    {
        $tags = $this->translator()->translate($rules, self::class)['properties']['tags'];

        self::assertIsArray($tags);
        self::assertSame($unique, $tags['uniqueItems'] ?? false);
    }

    /**
     * Test that a distinct rule on a deeper path leaves the items free.
     *
     * @return void
     */
    public function testDistinctRuleOnADeeperPathIsNotUnique(): void
    {
        $schema = $this->translator()->translate(['items' => 'array', 'items.*.id' => 'integer|distinct'], self::class);

        self::assertSame([
            'type'  => 'array',
            'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ], $schema['properties']['items']);
    }

    /**
     * Provide rules with JSON bodies on both sides of each keyword they export.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function ruleFidelityBodies(): iterable
    {
        yield 'strict distinct' => [['ids' => 'array', 'ids.*' => 'integer|distinct:strict'], ['{"ids":[1,1.0]}', '{"ids":[1,2]}']];

        yield 'distinct' => [['ids' => 'array', 'ids.*' => 'string|distinct'], ['{"ids":["a","a"]}', '{"ids":["a","b"]}']];

        yield 'case-insensitive regex' => [['code' => 'regex:/^abc$/i'], ['{"code":"ABC"}', '{"code":"abc"}']];

        yield 'bracket-delimited regex' => [['code' => 'regex:{^abc$}'], ['{"code":"abc"}', '{"code":"abcd"}']];

        yield 'case-insensitive bracket regex' => [['code' => 'regex:<^abc$>i'], ['{"code":"ABC"}', '{"code":"abc"}']];

        yield 'spaced regex' => [['code' => 'regex: /^abc$/u '], ['{"code":"abc"}', '{"code":"x"}']];

        yield 'quoted strict distinct' => [['ids' => 'array', 'ids.*' => 'numeric|distinct:"strict"'], ['{"ids":[1,1.0]}', '{"ids":[1,2]}']];

        yield 'not in integral float' => [['count' => 'integer|not_in:1.0E+14,-1.5'], ['{"count":100000000000000}', '{"count":-100000000000000}']];

        yield 'not in zero' => [['count' => 'numeric|not_in:0,5'], ['{"count":-0.0}', '{"count":0}', '{"count":5}', '{"count":5.0}', '{"count":6}']];

        yield 'not in fraction' => [['count' => 'numeric|not_in:0.50,1e3'], ['{"count":0.5}', '{"count":1000}', '{"count":1000.0}', '{"count":0.25}']];

        yield 'not in numeric string' => [['code' => 'string|not_in:1.0,a'], ['{"code":"1.0"}', '{"code":"a"}', '{"code":"b"}']];

        yield 'not in precision' => [['count' => 'numeric|not_in:0.123456789012345,9007199254740993'], ['{"count":0.123456789012345}', '{"count":9007199254740993.0}']];

        yield 'untyped not in' => [
            ['code' => 'not_in:1.0'],
            ['{"code":1}', '{"code":1.0}', '{"code":true}', '{"code":"1.0"}', '{"code":false}', '{"code":"2"}', '{"code":["1.0"]}', '{"code":[1,2]}', '{"code":[2]}'],
        ];

        yield 'not in empty' => [
            ['code' => 'not_in:, ,a'],
            ['{"code":""}', '{"code":" "}', '{"code":null}', '{"code":false}', '{"code":"a"}', '{"code":"b"}', '{"code":[""]}', '{"code":[" "]}', '{"code":["b"]}'],
        ];

        yield 'nullable not in empty' => [['code' => 'nullable|not_in:,a'], ['{"code":null}', '{"code":false}']];

        yield 'boolean not in' => [['flag' => 'boolean|not_in:1'], ['{"flag":true}', '{"flag":false}']];

        yield 'array not in' => [
            ['ids' => 'array|not_in:1,a,'],
            ['{"ids":[1]}', '{"ids":["1"]}', '{"ids":[1.0]}', '{"ids":[true]}', '{"ids":["a"]}', '{"ids":[""]}', '{"ids":[null]}', '{"ids":[2,"b",[1]]}'],
        ];

        yield 'array items not in' => [['ids' => 'array|not_in:2', 'ids.*' => 'integer'], ['{"ids":[1,2]}', '{"ids":[1,3]}']];

        yield 'overflowing bound' => [['count' => 'integer|lt:100000000000000000000'], ['{"count":9223372036854775807}']];

        yield 'unicode regex' => [['code' => 'regex:/^é+$/u'], ['{"code":"éé"}', '{"code":"e"}']];

        yield 'ip' => [['address' => 'ip'], ['{"address":"::1"}', '{"address":"127.0.0.1"}', '{"address":"nope"}']];

        yield 'ipv6' => [['address' => 'ipv6'], ['{"address":"::1"}', '{"address":"127.0.0.1"}']];

        yield 'date' => [['at' => 'date'], ['{"at":"2026-01-02T03:04:05+00:00"}', '{"at":"2026-01-02"}', '{"at":["x"]}']];

        yield 'alpha' => [['name' => 'alpha'], ['{"name":"Zoë"}', '{"name":"Zoë1"}', '{"name":"abc"}']];

        yield 'ascii alpha' => [['name' => 'alpha:ascii'], ['{"name":"Zoë"}', '{"name":"Zoe"}']];

        yield 'alpha dash' => [['name' => 'alpha_dash'], ['{"name":"a_b-1"}', '{"name":"a b"}']];

        yield 'starts with' => [['code' => 'starts_with:a.b'], ['{"code":"a.bc"}', '{"code":"axb"}']];

        yield 'ends with' => [['code' => 'string|ends_with:x,y'], ['{"code":"ay"}', '{"code":"ya"}']];

        yield 'greater than' => [['count' => 'integer|gt:0'], ['{"count":1}', '{"count":0}']];

        yield 'at most' => [['count' => 'numeric|lte:2.5'], ['{"count":2.5}', '{"count":2.6}']];

        yield 'multiple of' => [['count' => 'numeric|multiple_of:0.5'], ['{"count":1.5}', '{"count":1.25}']];

        yield 'integer digits' => [['pin' => 'integer|digits:4'], ['{"pin":1000}', '{"pin":999}', '{"pin":9999}', '{"pin":10000}']];

        yield 'string digits' => [['pin' => 'string|digits_between:2,3'], ['{"pin":"12"}', '{"pin":"1"}', '{"pin":"1a"}']];

        yield 'not in' => [['role' => 'integer|not_in:1,2'], ['{"role":1}', '{"role":3}']];

        yield 'accepted' => [['terms' => 'accepted'], ['{}', '{"terms":"yes"}', '{"terms":true}', '{"terms":1}', '{"terms":"no"}', '{"terms":null}']];

        yield 'declined' => [['terms' => 'boolean|declined'], ['{}', '{"terms":false}', '{"terms":true}']];
    }

    /**
     * Test that the schema accepts exactly the bodies the validator accepts.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $bodies
     * @return void
     */
    #[DataProvider('ruleFidelityBodies')]
    public function testRuleKeywordsAcceptWhatTheValidatorAccepts(array $rules, array $bodies): void
    {
        $schema = $this->translator()->translate($rules, self::class);

        foreach ($bodies as $body) {
            self::assertSame(
                Validator::make((array) json_decode($body, true, 512, JSON_THROW_ON_ERROR), $rules)->passes(),
                $this->isPayloadAcceptedBySchema($schema, $body),
                sprintf('The schema and the validator disagree on %s.', $body),
            );
        }
    }

    /**
     * Test that dotted keys weave into a nested object property.
     *
     * @return void
     */
    public function testDottedKeysBuildNestedObject(): void
    {
        $schema = $this->translator()->translate(['address.city' => 'required|string'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'address' => [
                    'type'       => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required'   => ['city'],
                ],
            ],
            'required' => ['address'],
        ], $schema);
    }

    /**
     * Test that a field.* sibling supplies the items schema of an array field.
     *
     * @return void
     */
    public function testStarKeyBuildsArrayItems(): void
    {
        $schema = $this->translator()->translate(['tags' => ['array'], 'tags.*' => 'integer'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'tags' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ], $schema);
    }

    /**
     * Test that a field.*.child grid weaves an array of objects.
     *
     * @return void
     */
    public function testStarChildGridBuildsArrayOfObjects(): void
    {
        $schema = $this->translator()->translate([
            'items'       => ['array'],
            'items.*.sku' => 'required|string',
            'items.*.qty' => 'integer',
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'items' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'sku' => ['type' => 'string'],
                            'qty' => ['type' => 'integer'],
                        ],
                        'required' => ['sku'],
                    ],
                ],
            ],
        ], $schema);
    }

    /**
     * Test that a required confirmed field gains a required confirmation.
     *
     * @return void
     */
    public function testRequiredConfirmedFieldRequiresItsSibling(): void
    {
        $schema = $this->translator()->translate(['password' => ['required', 'string', 'confirmed']], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'password'              => ['type' => 'string'],
                'password_confirmation' => ['type' => 'string', 'x-confirms' => 'password'],
            ],
            'required' => ['password', 'password_confirmation'],
        ], $schema);
    }

    /**
     * Test that an optional confirmed field requires confirmation when sent.
     *
     * @return void
     */
    public function testOptionalConfirmedFieldRequiresItsSiblingWhenSent(): void
    {
        $schema = $this->translator()->translate(['password' => ['sometimes', 'required', 'string', 'confirmed']], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'password'              => ['type' => 'string'],
                'password_confirmation' => ['type' => 'string', 'x-confirms' => 'password'],
            ],
            'dependentRequired' => ['password' => ['password_confirmation']],
        ], $schema);
    }

    /**
     * Test that a named confirmation field replaces the default sibling.
     *
     * @return void
     */
    public function testConfirmedRuleNamingItsFieldRequiresThatField(): void
    {
        $schema = $this->translator()->translate([
            'password'        => ['required', 'string', 'confirmed:repeat_password'],
            'repeat_password' => ['string', 'max:64'],
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'password'        => ['type' => 'string'],
                'repeat_password' => ['type' => 'string', 'maxLength' => 64, 'x-confirms' => 'password'],
            ],
            'required' => ['password', 'repeat_password'],
        ], $schema);
    }

    /**
     * Test that an untyped confirmed field gains a string confirmation.
     *
     * @return void
     */
    public function testConfirmedTypelessFieldGainsStringSibling(): void
    {
        $schema = $this->translator()->translate(['status' => ['in:active,inactive', 'confirmed']], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'status'              => ['enum' => ['active', 'inactive']],
                'status_confirmation' => ['type' => 'string', 'x-confirms' => 'status'],
            ],
            'dependentRequired' => ['status' => ['status_confirmation']],
        ], $schema);
    }

    /**
     * Test that a confirmation mirrors a non-string base type.
     *
     * @return void
     */
    public function testConfirmedTypedFieldMirrorsBaseType(): void
    {
        $schema = $this->translator()->translate(['count' => ['integer', 'confirmed']], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'count'              => ['type' => 'integer'],
                'count_confirmation' => ['type' => 'integer', 'x-confirms' => 'count'],
            ],
            'dependentRequired' => ['count' => ['count_confirmation']],
        ], $schema);
    }

    /**
     * Test that an unrecognised rule is skipped while its field is kept.
     *
     * @return void
     */
    public function testUnknownRuleIsSkippedKeepingField(): void
    {
        $schema = $this->translator()->translate(['f' => 'string|foobar'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => ['f' => ['type' => 'string']],
        ], $schema);
    }

    /**
     * Test that keys nested more than one level deep are woven best-effort.
     *
     * @return void
     */
    public function testDeeperNestingIsWovenBestEffort(): void
    {
        $schema = $this->translator()->translate(['a.b.c' => 'string'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'a' => [
                    'type'       => 'object',
                    'properties' => [
                        'b' => [
                            'type'       => 'object',
                            'properties' => ['c' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ], $schema);
    }

    /**
     * Test that a prohibited field is the false schema and loses its extras.
     *
     * @return void
     */
    public function testProhibitedFieldIsTheFalseSchemaAndNeverRequired(): void
    {
        $schema = $this->translator()->translate([
            'name'        => 'required|string',
            'email'       => ['required', 'prohibited', 'confirmed'],
            'meta'        => 'prohibited',
            'meta.source' => 'required|string',
            'tags'        => ['array', Rule::in(['a'])],
            'tags.*'      => 'prohibited',
            'kind'        => 'required|string|prohibited_if:name,x',
            'notes'       => 'string|prohibited_unless:name,y',
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'name'  => ['type' => 'string'],
                'email' => false,
                'meta'  => false,
                'tags'  => ['type' => 'array', 'items' => ['allOf' => [['enum' => ['a']], false]]],
                'kind'  => ['type' => 'string'],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['name', 'kind'],
            'allOf'    => [
                ['if' => ['properties' => ['name' => ['const' => 'x']], 'required' => ['name']], 'then' => ['properties' => ['kind' => false]]],
                ['if' => ['properties' => ['name' => ['const' => 'y']], 'required' => ['name']], 'else' => ['properties' => ['notes' => false]]],
            ],
        ], $schema);
    }

    /**
     * Test that a prohibited root body translates to an empty schema.
     *
     * @return void
     */
    public function testProhibitedRootTranslatesToAnEmptySchema(): void
    {
        self::assertSame([], $this->translator()->translate(['' => 'prohibited', 'name' => 'string'], self::class));
    }

    /**
     * Test that an item constraint stands alone beside an empty child.
     *
     * @return void
     */
    public function testUnconstrainedStarSiblingKeepsTheOwnItemConstraint(): void
    {
        $schema = $this->translator()->translate(['tags' => ['array', Rule::in(['a', 'b'])], 'tags.*' => 'sometimes'], self::class);

        self::assertSame(['type' => 'array', 'items' => ['enum' => ['a', 'b']]], $schema['properties']['tags']);
    }

    /**
     * Test that untranslatable fields are kept with an empty schema.
     *
     * @return void
     */
    public function testUntranslatableFieldsKeepAnEmptySchema(): void
    {
        $schema = $this->translator()->translate(['flag' => 'timezone', 'list' => 'array', 'list.*' => 'nullable'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'flag' => [],
                'list' => ['type' => 'array', 'items' => []],
            ],
        ], $schema);
    }

    /**
     * Test the conditional presence rules of the request example.
     *
     * @return void
     */
    public function testConditionalPresenceRulesRelateTheFieldsTheyName(): void
    {
        $schema = $this->translator()->translate([
            'credential' => ['sometimes', 'required', 'string'],
            'member_id'  => ['required_with:credential', 'required_without:group_id', 'nullable', 'uuid'],
            'group_id'   => ['nullable', 'uuid'],
        ], self::class);

        self::assertSame(['credential' => ['member_id']], $schema['dependentRequired']);
        self::assertSame([['required' => ['member_id']], ['required' => ['group_id']]], $schema['anyOf']);
        self::assertArrayNotHasKey('required', $schema);
    }

    /**
     * Provide presence-rule sets with bodies the validator accepts or refuses.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>}>
     */
    public static function presenceRules(): iterable
    {
        $uuid = '7b6f0c1e-5d3a-4c2b-9a8e-1f2d3c4b5a69';

        yield 'with and without' => [
            [
                'credential' => ['sometimes', 'required', 'string'],
                'member_id'  => ['required_with:credential', 'required_without:group_id', 'nullable', 'uuid'],
                'group_id'   => ['nullable', 'uuid'],
            ],
            [[], ['credential' => 'x'], ['credential' => 'x', 'member_id' => $uuid], ['group_id' => $uuid], ['member_id' => $uuid], ['credential' => 'x', 'group_id' => $uuid]],
        ];

        yield 'with all and without all' => [
            ['a' => 'string', 'b' => 'string', 'f' => 'required_with_all:a,b|string', 'g' => 'required_without_all:a,b|string'],
            [[], ['a' => 'x'], ['b' => 'x'], ['g' => 'x'], ['a' => 'x', 'b' => 'x'], ['a' => 'x', 'b' => 'x', 'f' => 'x'], ['g' => 'x', 'a' => 'x', 'b' => 'x', 'f' => 'x']],
        ];

        yield 'confirmed' => [
            ['password' => 'required|string|confirmed', 'pin' => 'sometimes|string|confirmed:pin_repeat'],
            [
                ['password' => 'x'],
                ['password' => 'x', 'password_confirmation' => 'x'],
                ['password' => 'x', 'password_confirmation' => 'x', 'pin' => 'y'],
                ['password' => 'x', 'password_confirmation' => 'x', 'pin' => 'y', 'pin_repeat' => 'y'],
            ],
        ];

        yield 'exclude and prohibited' => [
            ['a' => 'string', 'f' => 'exclude_if:a,x|required_with:a|string', 'g' => 'prohibited|required_without:a'],
            [[], ['a' => 'x'], ['a' => 'y', 'f' => 'z'], ['g' => 'z', 'a' => 'x']],
        ];

        yield 'array items' => [
            ['items' => 'required|array', 'items.*.a' => 'required_without:items.*.b|string', 'items.*.b' => 'string'],
            [['items' => [['a' => 'x'], ['b' => 'x']]], ['items' => [['a' => 'x', 'b' => 'y']]], ['items' => [['b' => 'x'], ['c' => 'x']]]],
        ];

        yield 'sign in' => [
            [
                'method'     => ['required', Rule::in(['password', 'passkey'])],
                'email'      => ['required_if:method,password', 'prohibited_unless:method,password', 'email'],
                'password'   => ['required_if:method,password', 'prohibited_unless:method,password', 'string'],
                'challenge'  => ['required_if:method,passkey', 'prohibited_unless:method,passkey', 'uuid'],
                'credential' => ['required_if:method,passkey', 'prohibited_unless:method,passkey', 'array'],
            ],
            [
                [],
                ['method' => 'password'],
                ['method' => 'password', 'email' => 'ada@example.com'],
                ['method' => 'password', 'email' => 'ada@example.com', 'password' => 'secret'],
                ['method' => 'password', 'email' => 'ada@example.com', 'password' => 'secret', 'challenge' => $uuid],
                ['method' => 'passkey', 'challenge' => $uuid],
                ['method' => 'passkey', 'challenge' => $uuid, 'credential' => ['id' => 'x', 'response' => ['data' => 'y']]],
                ['method' => 'passkey', 'challenge' => $uuid, 'credential' => ['x']],
                ['method' => 'passkey', 'challenge' => $uuid, 'credential' => ['id' => 'x'], 'password' => 'secret'],
                ['method' => 'other', 'email' => 'ada@example.com', 'password' => 'secret'],
            ],
        ];

        yield 'required unless with the other absent or null' => [
            ['n' => 'nullable|string', 'a' => 'required_unless:n,x|string'],
            [[], ['n' => 'x'], ['n' => 'y'], ['n' => null], ['n' => 'y', 'a' => 'z'], ['n' => null, 'a' => 'z']],
        ];

        yield 'prohibited with null values' => [
            ['n' => 'nullable|string', 'b' => 'prohibited_if:n,null|string', 'c' => 'prohibited_unless:n,NULL,x|string'],
            [['b' => 'z'], ['n' => 'y', 'b' => 'z'], ['n' => 'null', 'b' => 'z'], ['n' => null, 'c' => 'z'], ['c' => 'z'], ['n' => 'x', 'c' => 'z'], ['n' => 'y', 'c' => 'z']],
        ];

        yield 'boolean other' => [
            ['flag' => 'boolean', 'a' => 'required_if:flag,true|string', 'b' => 'prohibited_if:flag,1|string'],
            [['a' => 'x'], ['flag' => true], ['flag' => true, 'a' => 'x'], ['flag' => false], ['flag' => true, 'a' => 'x', 'b' => 'y']],
        ];

        yield 'boolean rule on an integer other' => [
            ['flag' => 'integer|boolean', 'a' => 'required_unless:flag,false|string', 'b' => 'prohibited_if:flag,true|string'],
            [[], ['flag' => 0], ['flag' => 1, 'a' => 'x'], ['flag' => 0, 'b' => 'x'], ['flag' => 1, 'a' => 'x', 'b' => 'y']],
        ];

        yield 'numeric other' => [
            ['count' => 'integer', 'a' => 'required_if:count,1.0|string', 'b' => 'prohibited_unless:count,2|string'],
            [[], ['count' => 1], ['count' => 1, 'a' => 'x'], ['count' => 2, 'b' => 'x'], ['count' => 3, 'b' => 'x'], ['b' => 'x']],
        ];

        yield 'absent parent' => [
            ['meta.kind' => 'string', 'meta.note' => 'required_unless:meta.kind,x|string'],
            [[], ['meta' => ['kind' => 'x']], ['meta' => ['note' => 'y']], ['meta' => ['kind' => 'y']]],
        ];

        yield 'array item values' => [
            ['items' => 'required|array', 'items.*.type' => 'required|string', 'items.*.url' => 'required_if:items.*.type,link|string'],
            [['items' => [['type' => 'link', 'url' => 'u'], ['type' => 'text']]], ['items' => [['type' => 'link']]]],
        ];

        yield 'accepted string other' => [
            ['terms' => 'string', 'a' => 'required_if_accepted:terms|string', 'b' => 'prohibited_if_accepted:terms|string'],
            [[], ['b' => 'y'], ['terms' => 'yes'], ['terms' => 'on', 'a' => 'x'], ['terms' => '1', 'a' => 'x', 'b' => 'y'], ['terms' => 'true']],
        ];

        yield 'accepted string other near misses' => [
            ['terms' => 'string', 'a' => 'required_if_accepted:terms|string', 'b' => 'prohibited_if_accepted:terms|string'],
            [['terms' => 'TRUE'], ['terms' => '01', 'b' => 'y'], ['terms' => 'no', 'b' => 'y'], ['terms' => '']],
        ];

        yield 'declined string other' => [
            ['terms' => 'nullable|string', 'a' => 'required_if_declined:terms|string', 'b' => 'prohibited_if_declined:terms|string'],
            [['terms' => 'no'], ['terms' => 'off', 'a' => 'x'], ['terms' => '0', 'a' => 'x', 'b' => 'y'], ['terms' => 'NO'], ['terms' => null, 'b' => 'y']],
        ];

        yield 'accepted and declined boolean other' => [
            ['flag' => 'boolean', 'a' => 'required_if_accepted:flag|string', 'b' => 'required_if_declined:flag|string'],
            [[], ['flag' => true], ['flag' => true, 'a' => 'x'], ['flag' => false], ['flag' => false, 'b' => 'x']],
        ];

        yield 'accepted other with its own acceptance' => [
            ['terms' => 'accepted', 'a' => 'prohibited_if_accepted:terms|string'],
            [['terms' => 'yes'], ['terms' => 1, 'a' => 'x'], ['terms' => true]],
        ];

        yield 'accepted other listing its values' => [
            ['terms' => ['required', Rule::in(['yes', 'later', 'no'])], 'a' => 'required_if_accepted:terms|string', 'b' => 'required_if_declined:terms|string'],
            [['terms' => 'yes'], ['terms' => 'yes', 'a' => 'x'], ['terms' => 'later'], ['terms' => 'no'], ['terms' => 'no', 'b' => 'x']],
        ];

        yield 'acceptance the other never holds' => [
            ['count' => 'integer|min:2', 'a' => 'required_if_accepted:count|string', 'b' => 'prohibited_if_declined:count|string'],
            [[], ['count' => 2], ['count' => 3, 'b' => 'x']],
        ];

        yield 'present if and unless' => [
            ['t' => 'nullable|string', 'a' => 'present_if:t,x|nullable|string', 'b' => 'present_unless:t,x|nullable|string'],
            [[], ['b' => 'y'], ['t' => null, 'b' => 'y'], ['t' => 'x'], ['t' => 'x', 'a' => null], ['t' => 'x', 'a' => ''], ['t' => 'y', 'b' => null], ['t' => 'y', 'b' => '']],
        ];

        yield 'present and required if null' => [
            ['t' => 'nullable|string', 'a' => 'present_if:t,null|nullable|string', 'b' => 'required_if:t,null|string'],
            [[], ['a' => null], ['t' => null], ['t' => null, 'a' => 'x'], ['t' => null, 'a' => 'x', 'b' => 'y'], ['t' => 'null', 'a' => 'x', 'b' => 'y'], ['t' => 'y']],
        ];

        yield 'present if null on an other without null' => [
            ['t' => 'string', 'a' => 'present_if:t,null|string'],
            [[], ['a' => 'x'], ['t' => 'null'], ['t' => 'y']],
        ];

        yield 'sometimes present if' => [
            ['t' => 'string', 'a' => 'sometimes|present_if:t,x|string', 'b' => 'sometimes|present_unless:t,x|string'],
            [[], ['t' => 'x'], ['t' => 'y'], ['t' => 'x', 'a' => 'z', 'b' => 'z']],
        ];

        yield 'missing if and unless' => [
            ['t' => 'string', 'a' => 'missing_if:t,x|nullable|string', 'b' => 'sometimes|missing_unless:t,x|string'],
            [[], ['t' => 'x'], ['t' => 'x', 'a' => null], ['t' => 'x', 'a' => ''], ['t' => 'y', 'a' => 'z'], ['b' => 'z'], ['t' => 'x', 'b' => 'z'], ['t' => 'y', 'b' => null]],
        ];

        yield 'missing if on a required field' => [
            ['t' => 'string', 'a' => 'required|missing_if:t,x|string'],
            [['a' => 'z'], ['t' => 'x', 'a' => 'z'], ['t' => 'x']],
        ];

        yield 'missing unless a value the other never holds' => [
            ['t' => 'integer', 'a' => 'missing_unless:t,x|string', 'b' => 'present_unless:t,x|string'],
            [[], ['b' => 'z'], ['t' => 1, 'b' => 'z'], ['a' => 'z', 'b' => 'z']],
        ];

        yield 'array item presence values' => [
            [
                'items'        => 'required|array',
                'items.*.type' => 'required|string',
                'items.*.url'  => 'present_if:items.*.type,link|string',
                'items.*.note' => 'missing_if:items.*.type,link',
            ],
            [
                ['items' => [['type' => 'link', 'url' => 'u'], ['type' => 'text', 'note' => 'n']]],
                ['items' => [['type' => 'link']]],
                ['items' => [['type' => 'link', 'url' => 'u', 'note' => 'n']]],
            ],
        ];

        yield 'conditional rule objects with a literal condition' => [
            [
                'a' => [Rule::requiredIf(true), 'string'],
                'b' => [Rule::requiredIf(false), 'string'],
                'c' => [Rule::requiredUnless(false), 'string'],
                'd' => [Rule::prohibitedIf(true)],
                'e' => [Rule::prohibitedUnless(true), 'string'],
                'f' => [Rule::prohibitedUnless(false)],
            ],
            [['a' => 'x'], ['c' => 'x'], ['a' => 'x', 'c' => 'x', 'b' => 'y', 'e' => 'y'], ['a' => 'x', 'c' => 'x', 'd' => 'y'], ['a' => 'x', 'c' => 'x', 'f' => 'y']],
        ];

        yield 'exclude rule objects with a literal condition' => [
            ['a' => [Rule::excludeIf(false), 'required', 'string'], 'b' => [Rule::excludeUnless(true), 'required_with:a', 'string']],
            [[], ['a' => 'x'], ['a' => 'x', 'b' => 'y'], ['b' => 'y']],
        ];

        yield 'present with any and all' => [
            ['p' => 'nullable|string', 'q' => 'nullable|string', 'a' => 'present_with:p,q|nullable|string', 'b' => 'present_with_all:p,q|nullable|string'],
            [[], ['p' => null], ['p' => null, 'a' => null], ['q' => 'x', 'a' => ''], ['p' => 'x', 'q' => 'y', 'a' => 'z'], ['p' => 'x', 'q' => null, 'a' => 'z', 'b' => null]],
        ];

        yield 'missing with any' => [
            ['p' => 'nullable|string', 'q' => 'nullable|string', 'a' => 'sometimes|missing_with:p,q|nullable|string'],
            [[], ['a' => 'y'], ['p' => null], ['p' => null, 'a' => 'y'], ['q' => 'x', 'a' => null]],
        ];

        yield 'missing with all' => [
            ['p' => 'nullable|string', 'q' => 'nullable|string', 'b' => 'required|missing_with_all:p,q|string', 'c' => 'missing_with_all:p,other|string'],
            [['b' => 'x'], ['p' => 'x', 'b' => 'x'], ['p' => 'x', 'q' => null, 'b' => 'x'], ['p' => 'x', 'q' => 'y'], ['p' => 'x', 'b' => 'z', 'c' => 'y']],
        ];
    }

    /**
     * Test that the schema accepts exactly what the validator accepts.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<array<string, mixed>>  $bodies
     * @return void
     */
    #[DataProvider('presenceRules')]
    public function testPresenceRulesAcceptWhatTheValidatorAccepts(array $rules, array $bodies): void
    {
        $schema = $this->translator()->translate($rules, self::class);

        foreach ($bodies as $body) {
            self::assertSame(
                Validator::make($body, $rules)->passes(),
                $this->isAcceptedBySchema($schema, $body),
                sprintf('The schema and the validator disagree on %s.', json_encode($body, JSON_THROW_ON_ERROR)),
            );
        }
    }

    /**
     * Test that nested presence rules reference their own object's fields.
     *
     * @return void
     */
    public function testNestedPresenceRulesReferenceTheirOwnObject(): void
    {
        $schema = $this->translator()->translate([
            'user.password' => ['required', 'string', 'confirmed:user.repeat'],
            'user.a'        => 'required_with:user.b',
            'user.b'        => 'string',
            'items'         => 'array',
            'items.*.a'     => 'required_without:items.*.b',
            'items.*.b'     => 'string',
            'slots.1.a'     => 'required_with:slots.1.b',
            'slots.1.b'     => 'string',
        ], self::class)['properties'];

        self::assertSame(['password', 'repeat'], $schema['user']['required']);
        self::assertSame(['type' => 'string', 'x-confirms' => 'password'], $schema['user']['properties']['repeat']);
        self::assertSame(['b' => ['a']], $schema['user']['dependentRequired']);
        self::assertSame([['required' => ['a']], ['required' => ['b']]], $schema['items']['items']['anyOf']);
        self::assertSame(['b' => ['a']], $schema['slots']['properties']['1']['dependentRequired']);
    }

    /**
     * Test that a presence rule with an unplaceable reference is skipped.
     *
     * @return void
     */
    public function testPresenceRuleReferenceOutsideItsObjectIsSkipped(): void
    {
        $schema = $this->translator()->translate([
            'b'         => 'string',
            'c'         => 'required_with:missing',
            'd'         => 'required_with_all:b,missing',
            'user.a'    => ['required_with:b', 'required_without:user.missing'],
            'user.p'    => ['string', 'confirmed:repeat'],
            'items.*.a' => 'required_with:b',
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'b'     => ['type' => 'string'],
                'c'     => [],
                'd'     => [],
                'user'  => ['type' => 'object', 'properties' => ['a' => [], 'p' => ['type' => 'string']]],
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => []]]],
            ],
            'required' => ['user'],
        ], $schema);
    }

    /**
     * Test that an integer top-level rules key documents a named property.
     *
     * @return void
     */
    public function testNumericTopLevelKeyIsAnObjectProperty(): void
    {
        $schema = $this->translator()->translate(['0' => ['required', 'string'], '1' => 'integer'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [0 => ['type' => 'string'], 1 => ['type' => 'integer']],
            'required'   => ['0'],
        ], $schema);
    }

    /**
     * Provide array fields whose rules constrain an element by its list index.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function indexedArrayProvider(): iterable
    {
        yield 'array' => [
            ['tags' => ['required', 'array'], 'tags.0' => ['required', 'string']],
            ['type' => ['object', 'array'], 'minItems' => 1, 'minProperties' => 1],
        ];

        yield 'nullable array' => [
            ['tags' => ['nullable', 'array', 'max:3'], 'tags.0' => 'string', 'tags.1.name' => 'string'],
            ['type' => ['object', 'array', 'null'], 'maxItems' => 3, 'maxProperties' => 3],
        ];

        yield 'array with items' => [
            ['tags' => 'array', 'tags.*' => 'string', 'tags.0' => ['required', 'string', 'max:5']],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ];

        yield 'array with named keys' => [
            ['tags' => 'array', 'tags.0' => 'string', 'tags.name' => ['required', 'string']],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
        ];
    }

    /**
     * Test that an index-keyed child is left out of an array's schema.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('indexedArrayProvider')]
    public function testIndexChildOfAnArrayFieldIsLeftOut(array $rules, array $expected): void
    {
        self::assertSame($expected, $this->translator()->translate($rules, self::class)['properties']['tags']);
    }

    /**
     * Test that an index child the array rule names documents its property,
     * while one it does not name is left out.
     *
     * @return void
     */
    public function testIndexChildTheArrayRuleNamesDocumentsItsProperty(): void
    {
        self::assertSame([
            'type'                 => ['object', 'array'],
            'properties'           => [0 => ['type' => 'string'], 'name' => []],
            'additionalProperties' => false,
            'maxItems'             => 1,
        ], $this->translator()->translate(['tags' => 'array:0,name', 'tags.0' => 'string', 'tags.1' => 'integer'], self::class)['properties']['tags']);
    }

    /**
     * Test that an index child of a non-array documents a named property.
     *
     * @return void
     */
    public function testIndexChildOfAnUntypedFieldIsAnObjectProperty(): void
    {
        $schema = $this->translator()->translate(['meta' => 'required', 'meta.0' => ['required', 'string'], 'meta.1' => 'integer'], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'meta' => [
                    'type'       => 'object',
                    'properties' => [0 => ['type' => 'string'], 1 => ['type' => 'integer']],
                    'required'   => ['0'],
                ],
            ],
            'required' => ['meta'],
        ], $schema);
    }

    /**
     * Provide array fields no child or key rule shapes, with their schemas.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function unkeyedArrayProvider(): iterable
    {
        yield 'bare' => [['tags' => 'array'], ['type' => ['object', 'array']]];
        yield 'nullable' => [['tags' => 'nullable|array'], ['type' => ['object', 'array', 'null']]];
        yield 'required' => [['tags' => 'required|array'], ['type' => ['object', 'array'], 'minItems' => 1, 'minProperties' => 1]];

        yield 'sized' => [
            ['tags' => 'array|between:1,3'],
            ['type' => ['object', 'array'], 'minItems' => 1, 'maxItems' => 3, 'minProperties' => 1, 'maxProperties' => 3],
        ];

        yield 'in' => [
            ['tags' => ['array', Rule::in(['a', 'b'])]],
            ['type' => ['object', 'array'], 'items' => ['enum' => ['a', 'b']], 'additionalProperties' => ['enum' => ['a', 'b']]],
        ];

        yield 'list' => [['tags' => 'array|list'], ['type' => 'array']];
        yield 'wildcard child' => [['tags' => 'array', 'tags.*' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]];
        yield 'index child' => [['tags' => 'array', 'tags.0' => 'string'], ['type' => ['object', 'array']]];
    }

    /**
     * Test that an array field no child or key rule shapes documents an object
     * of any keys or a list.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('unkeyedArrayProvider')]
    public function testUnkeyedArrayFieldDocumentsAnObjectOrAList(array $rules, array $expected): void
    {
        self::assertSame($expected, $this->translator()->translate($rules, self::class)['properties']['tags']);
    }

    /**
     * Provide arrays with named children or keys, with their schemas.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function keyedArrayProvider(): iterable
    {
        yield 'optional named child' => [
            ['tags' => 'array', 'tags.name' => 'sometimes|string'],
            ['type' => ['object', 'array'], 'properties' => ['name' => ['type' => 'string']]],
        ];

        yield 'nullable' => [
            ['tags' => 'nullable|array', 'tags.name' => 'string'],
            ['type' => ['object', 'array', 'null'], 'properties' => ['name' => ['type' => 'string']]],
        ];

        yield 'sized' => [
            ['tags' => 'array|between:1,3', 'tags.name' => 'string'],
            [
                'type'          => ['object', 'array'],
                'minItems'      => 1,
                'maxItems'      => 3,
                'properties'    => ['name' => ['type' => 'string']],
                'minProperties' => 1,
                'maxProperties' => 3,
            ],
        ];

        yield 'required named child' => [
            ['tags' => 'nullable|array|in:a|min:1', 'tags.name' => 'required|string'],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'minProperties' => 1],
        ];

        yield 'list' => [
            ['tags' => 'list', 'tags.name' => 'required|string', 'tags.0' => 'string'],
            [],
        ];

        yield 'list with items' => [
            ['tags' => 'list', 'tags.*' => 'string', 'tags.name' => 'integer'],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ];

        yield 'array keys' => [
            ['tags' => 'array:name,email'],
            ['type' => ['object', 'array'], 'properties' => ['name' => [], 'email' => []], 'additionalProperties' => false, 'maxItems' => 0],
        ];

        yield 'array keys with children' => [
            ['tags' => ['array', 'array:name,"e,mail"'], 'tags.name' => 'string', 'tags.extra' => 'string'],
            [
                'type'                 => ['object', 'array'],
                'properties'           => ['name' => ['type' => 'string'], 'extra' => false, 'e,mail' => []],
                'additionalProperties' => false,
                'maxItems'             => 0,
            ],
        ];

        yield 'array keys left empty' => [
            ['tags' => 'array:'],
            ['type' => ['object', 'array'], 'properties' => ['' => []], 'additionalProperties' => false, 'maxItems' => 0],
        ];

        yield 'array keys naming indices' => [
            ['tags' => 'array:0,1,x|max:5'],
            [
                'type'                 => ['object', 'array'],
                'maxItems'             => 2,
                'properties'           => [0 => [], 1 => [], 'x' => []],
                'additionalProperties' => false,
                'maxProperties'        => 5,
            ],
        ];

        yield 'array keys under a lower size' => [
            ['tags' => 'array:0,1|max:1'],
            [
                'type'                 => ['object', 'array'],
                'maxItems'             => 1,
                'properties'           => [0 => [], 1 => []],
                'additionalProperties' => false,
                'maxProperties'        => 1,
            ],
        ];

        yield 'array keys with a required child' => [
            ['tags' => 'array:name', 'tags.name' => 'required|string'],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false],
        ];
    }

    /**
     * Test that a named-key array documents both object and list forms.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('keyedArrayProvider')]
    public function testKeyedArrayFieldDocumentsItsObjectAndListForms(array $rules, array $expected): void
    {
        self::assertSame($expected, $this->translator()->translate($rules, self::class)['properties']['tags']);
    }

    /**
     * Test that a key its own child rule also requires is listed once.
     *
     * @return void
     */
    public function testRequiredArrayKeysMergeWithTheChildrensOwn(): void
    {
        $schema = $this->translator()->translate([
            'address'      => 'array|required_array_keys:city,line_1',
            'address.city' => 'required|string',
            'address.zip'  => 'required|string',
        ], self::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => ['city' => ['type' => 'string'], 'zip' => ['type' => 'string'], 'line_1' => []],
            'required'   => ['city', 'zip', 'line_1'],
        ], $schema['properties']['address']);
    }

    /**
     * Provide arrays with named children or keys, with bodies to check.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function keyedArrayBodies(): iterable
    {
        yield 'optional named child' => [
            ['tags' => 'array', 'tags.name' => 'sometimes|string'],
            ['{"tags":["a"]}', '{"tags":[]}', '{"tags":{}}', '{"tags":{"name":"x"}}', '{"tags":{"name":1}}', '{"tags":{"other":1}}', '{"tags":"a"}'],
        ];

        yield 'nullable' => [
            ['tags' => 'nullable|array', 'tags.name' => 'string'],
            ['{"tags":null}', '{"tags":["a"]}', '{"tags":{"name":"x"}}', '{"tags":{"name":null}}'],
        ];

        yield 'sized' => [
            ['tags' => 'array|min:2|max:3', 'tags.name' => 'sometimes|string'],
            ['{"tags":{"name":"x"}}', '{"tags":{"name":"x","a":1}}', '{"tags":{"a":1,"b":2,"c":3,"d":4}}', '{"tags":["a"]}', '{"tags":["a","b"]}', '{"tags":["a","b","c","d"]}'],
        ];

        yield 'required named child' => [
            ['tags' => 'nullable|array', 'tags.name' => 'required|string'],
            ['{"tags":null}', '{"tags":[]}', '{"tags":["a"]}', '{"tags":{"name":"x"}}', '{"tags":{"other":"x"}}'],
        ];

        yield 'required with a named sibling' => [
            ['tags' => 'array', 'tags.a' => 'required_with:tags.b|string', 'tags.b' => 'string'],
            ['{"tags":["x"]}', '{"tags":{"b":"y"}}', '{"tags":{"a":"x","b":"y"}}'],
        ];

        yield 'confirmed' => [
            ['tags' => 'array|confirmed', 'tags.name' => 'sometimes|string'],
            ['{"tags":{"name":"x"},"tags_confirmation":{"name":"x"}}', '{"tags":["a"],"tags_confirmation":["a"]}', '{"tags":["a"]}'],
        ];

        yield 'list' => [
            ['tags' => 'list', 'tags.name' => 'sometimes|string', 'tags.0' => 'string'],
            ['{"tags":["a"]}', '{"tags":[]}', '{"tags":{}}', '{"tags":{"0":"a"}}'],
        ];

        yield 'array keys' => [
            ['tags' => 'array:name,email', 'tags.name' => 'sometimes|string', 'tags.extra' => 'sometimes|string'],
            ['{"tags":[]}', '{"tags":["a"]}', '{"tags":{"name":"x"}}', '{"tags":{"email":1}}', '{"tags":{"name":1}}', '{"tags":{"zzz":"x"}}', '{"tags":{"extra":"x"}}'],
        ];

        yield 'array keys naming indices' => [
            ['tags' => 'array:0,1,x'],
            ['{"tags":["a"]}', '{"tags":["a","b"]}', '{"tags":["a","b","c"]}', '{"tags":{"x":1}}', '{"tags":{"y":1}}'],
        ];
    }

    /**
     * Provide arrays whose rules require keys, with bodies to check.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function requiredKeyBodies(): iterable
    {
        yield 'nullable with children' => [
            [
                'address'        => ['sometimes', 'nullable', 'array:line_1,line_2,city', 'required_array_keys:line_1,city'],
                'address.line_1' => ['required_with:address', 'string'],
                'address.line_2' => ['nullable', 'string'],
                'address.city'   => ['required_with:address', 'string'],
            ],
            [
                '{}',
                '{"address":null}',
                '{"address":{}}',
                '{"address":[]}',
                '{"address":["a"]}',
                '{"address":{"line_1":"a"}}',
                '{"address":{"line_1":"a","city":"b"}}',
                '{"address":{"line_1":"a","city":"b","zip":"c"}}',
            ],
        ];

        yield 'not nullable' => [['tags' => 'array|required_array_keys:a'], ['{}', '{"tags":null}', '{"tags":{"a":1}}']];
        yield 'without an array rule' => [['tags' => 'required_array_keys:a', 'tags.2' => 'required|string'], ['{"tags":"a"}', '{"tags":{"a":1}}', '{"tags":{"a":1,"2":"b"}}']];
        yield 'several rules' => [['tags' => 'array|required_array_keys:a|required_array_keys:b'], ['{"tags":{"a":1}}', '{"tags":{"a":1,"b":1}}']];
        yield 'an index' => [['tags' => 'nullable|array|required_array_keys:0'], ['{"tags":null}', '{"tags":[]}', '{"tags":{}}', '{"tags":["a"]}', '{"tags":{"a":1}}']];
        yield 'indices with a gap' => [['tags' => 'array|required_array_keys:0,2'], ['{"tags":["a","b"]}', '{"tags":["a","b","c"]}', '{"tags":{"0":"a","2":"c"}}']];
        yield 'an index under a higher size' => [['tags' => 'array|min:3|required_array_keys:0'], ['{"tags":["a"]}', '{"tags":["a","b","c"]}']];
        yield 'an index and a name' => [['tags' => 'array|required_array_keys:0,a'], ['{"tags":["a"]}', '{"tags":{"0":"a","a":"b"}}', '{"tags":{"a":"b"}}']];
        yield 'an index rule beside a name' => [['tags' => 'array|required_array_keys:0,a', 'tags.0' => 'integer'], ['{"tags":{"0":1,"a":"b"}}', '{"tags":{"0":"x","a":"b"}}']];
        yield 'a padded index' => [['tags' => 'array|required_array_keys:00'], ['{"tags":["a"]}', '{"tags":{"00":"a"}}']];
        yield 'named with item rules' => [
            ['tags' => 'nullable|array|max:2|required_array_keys:a', 'tags.*' => 'string'],
            ['{"tags":null}', '{"tags":["a"]}', '{"tags":{"a":"x"}}', '{"tags":{"b":"x"}}', '{"tags":{"a":1}}', '{"tags":{"a":"x","b":"x","c":"x"}}'],
        ];
        yield 'an index with item rules' => [['tags' => 'array|required_array_keys:1', 'tags.*' => 'string'], ['{"tags":["a"]}', '{"tags":["a","b"]}', '{"tags":["a",1]}']];
        yield 'nullable item rules' => [['tags' => 'nullable|array', 'tags.*' => 'string'], ['{"tags":null}', '{"tags":["a"]}', '{"tags":[1]}']];
        yield 'named on a unique list' => [['tags' => 'array|required_array_keys:a', 'tags.*' => 'distinct|string'], ['{"tags":["a"]}', '{"tags":{"a":"x","b":"y"}}']];
    }

    /**
     * Provide array fields no child or key rule shapes, with bodies to check.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function unkeyedArrayBodies(): iterable
    {
        yield 'unkeyed' => [
            ['tags' => 'array'],
            ['{"tags":{"id":"x","response":{"data":1}}}', '{"tags":["x"]}', '{"tags":{}}', '{"tags":[]}', '{"tags":"x"}'],
        ];

        yield 'unkeyed required' => [['tags' => 'required|array'], ['{}', '{"tags":{}}', '{"tags":[]}', '{"tags":{"a":1}}']];
        yield 'unkeyed sized' => [['tags' => 'array|max:1'], ['{"tags":{"a":1}}', '{"tags":{"a":1,"b":2}}']];
        yield 'unkeyed in' => [['tags' => ['array', Rule::in(['a'])]], ['{"tags":{"k":"a"}}', '{"tags":{"k":"b"}}', '{"tags":["a"]}']];
        yield 'unkeyed list' => [['tags' => 'array|list'], ['{"tags":{"a":1}}', '{"tags":[1]}']];
    }

    /**
     * Test that the schema accepts exactly what the validator accepts.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $bodies
     * @return void
     */
    #[DataProvider('keyedArrayBodies')]
    #[DataProvider('unkeyedArrayBodies')]
    #[DataProvider('requiredKeyBodies')]
    public function testKeyedArrayFieldAcceptsWhatTheValidatorAccepts(array $rules, array $bodies): void
    {
        $schema = $this->translator()->translate($rules, self::class);

        foreach ($bodies as $body) {
            self::assertSame(
                Validator::make((array) json_decode($body, true, 512, JSON_THROW_ON_ERROR), $rules)->passes(),
                $this->isPayloadAcceptedBySchema($schema, $body),
                sprintf('The schema and the validator disagree on %s.', $body),
            );
        }
    }

    /**
     * Provide fields refusing empties or requiring parent fields, with schemas.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: array<string, mixed>}>
     */
    public static function requiredPresenceProvider(): iterable
    {
        yield 'required keyed array' => [
            ['tags' => 'required|array', 'tags.name' => 'sometimes|string'],
            'tags',
            ['type' => ['object', 'array'], 'minItems' => 1, 'properties' => ['name' => ['type' => 'string']], 'minProperties' => 1],
        ];

        yield 'filled keyed array above one' => [
            ['tags' => 'filled|array|min:2', 'tags.name' => 'sometimes|string'],
            'tags',
            ['type' => ['object', 'array'], 'minItems' => 2, 'properties' => ['name' => ['type' => 'string']], 'minProperties' => 2],
        ];

        yield 'required untyped parent' => [
            ['meta' => 'required', 'meta.x' => 'sometimes|string'],
            'meta',
            ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'minProperties' => 1],
        ];

        yield 'nullable untyped parent' => [
            ['meta' => 'nullable', 'meta.x' => 'sometimes|string'],
            'meta',
            ['type' => ['object', 'null'], 'properties' => ['x' => ['type' => 'string']]],
        ];

        yield 'required nullable untyped parent' => [
            ['meta' => 'required|nullable', 'meta.x' => 'sometimes|string'],
            'meta',
            ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'minProperties' => 1],
        ];

        yield 'nullable untyped parent with a required child' => [
            ['meta' => 'nullable', 'meta.x' => 'required|string'],
            'meta',
            ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']],
        ];

        yield 'nullable array with a child required without its sibling' => [
            ['address' => 'nullable|array', 'address.city' => 'required_without:address.zip', 'address.zip' => 'string'],
            'address',
            ['type' => 'object', 'properties' => ['city' => [], 'zip' => ['type' => 'string']], 'anyOf' => [['required' => ['city']], ['required' => ['zip']]]],
        ];

        yield 'required array holding a required child' => [
            ['address' => 'required|array', 'address.city' => 'required'],
            'address',
            ['type' => 'object', 'properties' => ['city' => []], 'required' => ['city'], 'minProperties' => 1],
        ];

        yield 'nullable array with a required index' => [
            ['tags' => 'nullable|array', 'tags.0' => 'required|string', 'tags.name' => 'sometimes|string'],
            'tags',
            ['type' => ['object', 'array'], 'properties' => ['name' => ['type' => 'string']]],
        ];

        yield 'nullable wildcard element holding a required field' => [
            ['items' => 'array', 'items.*' => 'nullable', 'items.*.name' => 'required'],
            'items',
            ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => []], 'required' => ['name']]],
        ];

        yield 'deeply nested required field' => [
            ['a' => 'nullable', 'a.b' => 'sometimes|nullable', 'a.b.c' => 'required'],
            'a',
            ['type' => 'object', 'properties' => ['b' => ['type' => 'object', 'properties' => ['c' => []], 'required' => ['c']]], 'required' => ['b']],
        ];

        yield 'array with a required index and a required named child' => [
            ['tags' => 'array', 'tags.0' => 'required', 'tags.name' => 'required'],
            'tags',
            ['type' => 'object', 'properties' => ['name' => []], 'required' => ['name']],
        ];

        yield 'array with a named child required and holding one required without the array' => [
            ['tags' => 'array', 'tags.name' => 'required', 'tags.name.sub' => 'required_without:tags'],
            'tags',
            ['type' => 'object', 'properties' => ['name' => ['type' => 'object', 'properties' => ['sub' => []], 'minProperties' => 1]], 'required' => ['name']],
        ];

        yield 'array with a child required without the array' => [
            ['address' => 'nullable|array', 'address.city' => 'required_without:address'],
            'address',
            ['type' => ['object', 'array'], 'properties' => ['city' => []]],
        ];

        yield 'required array beneath an excludable parent' => [
            ['meta' => 'exclude|array', 'meta.tags' => 'required|nullable|array', 'meta.x.y' => 'required'],
            'meta',
            ['type' => ['object', 'array'], 'properties' => ['tags' => ['type' => ['object', 'array', 'null']], 'x' => ['type' => 'object', 'properties' => ['y' => []]]]],
        ];

        yield 'excludable parent' => [
            ['a' => 'string', 'meta' => 'exclude_if:a,x|nullable', 'meta.x' => 'required'],
            'meta',
            ['type' => ['object', 'null'], 'properties' => ['x' => []]],
        ];
    }

    /**
     * Test that refused empties and demanded parents shape the schema.
     *
     * @param  array<string, mixed>  $rules
     * @param  string  $field
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('requiredPresenceProvider')]
    public function testRequiredPresenceShapesTheFieldSchema(array $rules, string $field, array $expected): void
    {
        self::assertSame($expected, $this->translator()->translate($rules, self::class)['properties'][$field]);
    }

    /**
     * Provide fields requiring parent fields, with the required top fields.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function requiredParentProvider(): iterable
    {
        yield 'required child' => [['address' => 'array', 'address.city' => 'required'], ['address']];
        yield 'undeclared parent' => [['address.city' => 'required'], ['address']];
        yield 'sometimes parent' => [['address' => 'sometimes|array', 'address.city' => 'required'], ['address']];
        yield 'nullable parent' => [['address' => 'nullable|array', 'address.city' => 'required'], ['address']];
        yield 'list parent' => [['tags' => 'list', 'tags.name' => 'required'], ['tags']];
        yield 'required index' => [['tags' => 'array', 'tags.0' => 'required'], ['tags']];
        yield 'deep child' => [['p.q.r' => 'required'], ['p']];
        yield 'deep child beneath a sometimes node' => [['p' => 'array', 'p.q' => 'sometimes|array', 'p.q.r' => 'required'], ['p']];
        yield 'present child' => [['address.city' => 'present'], ['address']];
        yield 'required without within' => [['address.city' => 'required_without:address.zip', 'address.zip' => 'string'], ['address']];
        yield 'required without the parent' => [['address.city' => 'required_without:address'], ['address']];
        yield 'required without any within' => [['other' => 'string', 'address.city' => 'required_without:other,address.zip'], ['address']];
        yield 'required without all within' => [['address.city' => 'required_without_all:address.zip,address.st'], ['address']];
        yield 'sometimes child' => [['address' => 'array', 'address.city' => 'sometimes|required'], []];
        yield 'excludable child' => [['a' => 'string', 'address.city' => 'exclude_if:a,x|required'], []];
        yield 'excludable parent' => [['a' => 'string', 'address' => 'exclude_if:a,x|array', 'address.city' => 'required'], []];
        yield 'excludable middle' => [['a' => 'string', 'x.y' => 'exclude_if:a,x|array', 'x.y.z' => 'required'], []];
        yield 'excludable grandparent' => [['p' => 'exclude|array', 'p.q.r' => 'required'], []];
        yield 'required parent of an excludable child' => [['p' => 'required|array', 'p.q' => 'exclude_if:x,y|required'], ['p']];
        yield 'wildcard parent' => [['items' => 'array', 'items.*.name' => 'required'], []];
        yield 'wildcard middle' => [['w.*.b.c' => 'required'], []];
        yield 'required with' => [['address.city' => 'required_with:address.zip', 'address.zip' => 'string'], []];
        yield 'required with all' => [['address.city' => 'required_with_all:address.zip'], []];
        yield 'required without outside' => [['other' => 'string', 'address.city' => 'required_without:other'], []];
        yield 'required without all mixed' => [['other' => 'string', 'address.city' => 'required_without_all:other,address.zip'], []];
        yield 'prohibited parent' => [['tags' => 'prohibited', 'tags.name' => 'required'], []];
        yield 'present if null within' => [['address.city' => 'present_if:address.type,null'], ['address']];
        yield 'present unless within' => [['address.city' => 'present_unless:address.type,x'], ['address']];
        yield 'present if within' => [['address.city' => 'present_if:address.type,x'], []];
        yield 'required if accepted within' => [['address.city' => 'required_if_accepted:address.type'], []];
        yield 'missing unless within' => [['address.city' => 'missing_unless:address.type,x'], []];
    }

    /**
     * Test that a parent is required when a field refuses its absence.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $required
     * @return void
     */
    #[DataProvider('requiredParentProvider')]
    public function testParentIsRequiredWhenItsFieldsRefuseItMissing(array $rules, array $required): void
    {
        self::assertSame($required, $this->translator()->translate($rules, self::class)['required'] ?? []);
    }

    /**
     * Provide fields refusing empties or requiring parent fields, with bodies.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function requiredPresenceBodies(): iterable
    {
        yield 'required array' => [
            ['tags' => 'required|array'],
            ['{}', '{"tags":[]}', '{"tags":{}}', '{"tags":null}', '{"tags":["a"]}'],
        ];

        yield 'required nullable array' => [
            ['tags' => 'nullable|required|array'],
            ['{"tags":[]}', '{"tags":null}', '{"tags":["a"]}'],
        ];

        yield 'present array' => [
            ['tags' => 'present|array'],
            ['{}', '{"tags":[]}', '{"tags":null}', '{"tags":["a"]}'],
        ];

        yield 'present child' => [
            ['address' => 'array', 'address.city' => 'present'],
            ['{}', '{"address":{}}', '{"address":{"city":null}}'],
        ];

        yield 'filled array' => [
            ['tags' => 'filled|array'],
            ['{}', '{"tags":[]}', '{"tags":null}', '{"tags":["a"]}'],
        ];

        yield 'filled nullable array' => [
            ['tags' => 'nullable|filled|array'],
            ['{}', '{"tags":null}', '{"tags":[]}'],
        ];

        yield 'sometimes required array' => [
            ['tags' => 'sometimes|required|array'],
            ['{}', '{"tags":[]}', '{"tags":["a"]}'],
        ];

        yield 'required sized arrays' => [
            ['a' => 'required|array|size:0', 'b' => 'required|array|between:0,2', 'c' => 'sometimes|required|array|min:2'],
            ['{"a":[],"b":["x"]}', '{"a":["x"],"b":["x"]}', '{"a":["x"],"b":[]}', '{"a":["x"],"b":["x"],"c":["x"]}'],
        ];

        yield 'excluded required array' => [
            ['a' => 'string', 'tags' => 'exclude_if:a,x|required|array'],
            ['{"a":"x"}', '{"a":"x","tags":[]}', '{"a":"y","tags":["z"]}'],
        ];

        yield 'required nullable string' => [
            ['s' => 'required|nullable|string', 't' => 'sometimes|filled|nullable|string'],
            ['{"s":null}', '{"s":"x"}', '{"s":"x","t":null}', '{"s":"x","t":"y"}'],
        ];

        yield 'required keyed array' => [
            ['tags' => 'required|array', 'tags.name' => 'sometimes|string'],
            ['{}', '{"tags":[]}', '{"tags":{}}', '{"tags":["a"]}', '{"tags":{"name":"x"}}', '{"tags":{"other":1}}'],
        ];

        yield 'required untyped parent' => [
            ['meta' => 'required', 'meta.x' => 'sometimes|string'],
            ['{"meta":{}}', '{"meta":[]}', '{"meta":{"y":1}}', '{"meta":{"x":"a"}}', '{"meta":null}'],
        ];

        yield 'required child' => [
            ['address' => 'array', 'address.city' => 'required'],
            ['{}', '{"address":{}}', '{"address":[]}', '{"address":["x"]}', '{"address":null}', '{"address":{"city":"x"}}'],
        ];

        yield 'sometimes parent' => [
            ['address' => 'sometimes|array', 'address.city' => 'required'],
            ['{}', '{"address":{"city":"x"}}'],
        ];

        yield 'nullable parent' => [
            ['address' => 'nullable|array', 'address.city' => 'required'],
            ['{}', '{"address":null}', '{"address":{"city":"x"}}'],
        ];

        yield 'sometimes child' => [
            ['address' => 'array', 'address.city' => 'sometimes|required'],
            ['{}', '{"address":{}}', '{"address":{"city":"x"}}'],
        ];

        yield 'excluded child' => [
            ['a' => 'string', 'address' => 'array', 'address.city' => 'exclude_if:a,x|required'],
            ['{"a":"x"}', '{"a":"y","address":{"city":"z"}}'],
        ];

        yield 'excluded parent' => [
            ['a' => 'string', 'address' => 'exclude_if:a,x|array', 'address.city' => 'required'],
            ['{"a":"x"}', '{"a":"y","address":{"city":"z"}}'],
        ];

        yield 'excluded grandparent' => [
            ['a' => 'exclude|array', 'a.b' => 'required|array', 'a.c' => 'array', 'a.c.d' => 'required'],
            ['{"a":{}}', '{"a":{"b":[]}}', '{"a":{"c":{}}}', '{}'],
        ];

        yield 'excluded element' => [
            ['a' => 'array', 'a.0' => 'exclude', 'a.*.b' => 'filled|array', 'c' => 'array', 'c.0' => 'exclude', 'c.*' => 'filled|array'],
            ['{"a":[{"b":[]}]}', '{"a":[]}', '{"c":[[]]}', '{}'],
        ];

        yield 'excluded by a rule object' => [
            ['a' => [Rule::excludeIf(true), 'array'], 'a.b' => 'required', 'c' => [Rule::excludeUnless(false)], 'c.d' => 'required'],
            ['{}', '{"a":{}}'],
        ];

        yield 'required without the parent or its index' => [
            ['a' => 'nullable|array', 'a.city' => 'required_without:a', 'b' => 'array', 'b.city' => 'required_without_all:b.0,b.zip', 'b.zip' => 'string'],
            ['{"a":["x"],"b":["x"]}', '{"a":{"city":"x"},"b":{"zip":"y"}}', '{"a":null,"b":["x"]}', '{"a":["x"]}'],
        ];

        yield 'required beneath an index' => [
            ['a' => 'array', 'a.0.b' => 'required', 'a.name' => 'sometimes|string'],
            ['{"a":[{"b":1}]}', '{}'],
        ];

        yield 'excluded nullable parent' => [
            ['a' => 'string', 'meta' => 'exclude_if:a,x|nullable', 'meta.x' => 'required'],
            ['{"a":"x","meta":null}', '{"a":"y","meta":{"x":1}}'],
        ];

        yield 'wildcard parent' => [
            ['items' => 'array', 'items.*.name' => 'required'],
            ['{}', '{"items":[]}', '{"items":[{}]}', '{"items":[{"name":"x"}]}'],
        ];

        yield 'nullable wildcard element' => [
            ['items' => 'array', 'items.*' => 'nullable', 'items.*.name' => 'required'],
            ['{"items":[null]}', '{"items":[{"name":"x"}]}'],
        ];

        yield 'deep' => [
            ['a' => 'nullable', 'a.b' => 'sometimes|nullable', 'a.b.c' => 'required'],
            ['{}', '{"a":null}', '{"a":{}}', '{"a":{"b":null}}', '{"a":{"b":{}}}', '{"a":{"b":{"c":1}}}'],
        ];

        yield 'required with' => [
            ['address' => 'array', 'address.city' => 'required_with:address.zip', 'address.zip' => 'string'],
            ['{}', '{"address":{"zip":"x"}}', '{"address":{"city":"x","zip":"y"}}'],
        ];

        yield 'required without' => [
            ['address' => 'nullable|array', 'address.city' => 'required_without:address.zip', 'address.zip' => 'string'],
            ['{}', '{"address":null}', '{"address":["x"]}', '{"address":{}}', '{"address":{"zip":"x"}}', '{"address":{"city":"x"}}'],
        ];

        yield 'required without outside' => [
            ['other' => 'string', 'address' => 'array', 'address.city' => 'required_without:other'],
            ['{"other":"x"}', '{"other":"x","address":{}}'],
        ];

        yield 'required without any' => [
            ['other' => 'string', 'address' => 'array', 'address.city' => 'required_without:other,address.zip', 'address.zip' => 'string'],
            ['{"other":"x"}', '{"other":"x","address":{"zip":"y"}}'],
        ];

        yield 'required without all' => [
            ['address' => 'array', 'address.city' => 'required_without_all:address.zip,address.st', 'address.zip' => 'string', 'address.st' => 'string'],
            ['{}', '{"address":{"zip":"x"}}', '{"address":{}}'],
        ];

        yield 'nullable untyped parent' => [
            ['meta' => 'nullable', 'meta.x' => 'sometimes|string'],
            ['{}', '{"meta":null}', '{"meta":{}}', '{"meta":{"x":"a"}}', '{"meta":{"x":1}}'],
        ];

        yield 'nullable untyped parent with a required child' => [
            ['meta' => 'nullable', 'meta.x' => 'required|string'],
            ['{}', '{"meta":null}', '{"meta":{}}', '{"meta":{"x":"a"}}'],
        ];

        yield 'required index' => [
            ['tags' => 'nullable|array', 'tags.0' => 'required|string'],
            ['{}', '{"tags":null}', '{"tags":["a"]}'],
        ];

        yield 'present if and unless within' => [
            ['m' => 'array', 'm.t' => 'nullable|string', 'm.a' => 'present_if:m.t,null', 'm.b' => 'present_unless:m.t,x'],
            ['{}', '{"m":{}}', '{"m":{"a":1}}', '{"m":{"a":1,"b":2}}', '{"m":{"t":"x"}}', '{"m":{"t":"y","b":2}}'],
        ];

        yield 'present unless a named or numeric key' => [
            ['m' => 'array', 'm.a' => 'present_unless:m.k,x', 'n' => 'array', 'n.a' => 'present_unless:n.0,x'],
            ['{"m":["x"],"n":["x"]}', '{"m":{"a":1},"n":["x"]}', '{"m":{"k":"x"},"n":["x"]}', '{"m":{"k":"x"},"n":{"a":1}}'],
        ];
    }

    /**
     * Test that the schema accepts exactly what the validator accepts.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $bodies
     * @return void
     */
    #[DataProvider('requiredPresenceBodies')]
    public function testRequiredPresenceAcceptsWhatTheValidatorAccepts(array $rules, array $bodies): void
    {
        $schema = $this->translator()->translate($rules, self::class);

        foreach ($bodies as $body) {
            self::assertSame(
                Validator::make((array) json_decode($body, true, 512, JSON_THROW_ON_ERROR), $rules)->passes(),
                $this->isPayloadAcceptedBySchema($schema, $body),
                sprintf('The schema and the validator disagree on %s.', $body),
            );
        }
    }

    /**
     * Test that a rule object's schema lands on its field, which stays
     * nullable.
     *
     * @return void
     */
    public function testRuleSchemaLandsOnANullableField(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'format' => 'uri', 'pattern' => '^https://'],
            $this->translator()->translate(['url' => ['nullable', 'string', new HttpsUrl]], self::class)['properties']['url'],
        );
    }

    /**
     * Test that a rule object's minimum property count on a required object
     * outlasts the one shaping the object writes, which still applies alone.
     *
     * @return void
     */
    public function testRuleSchemaPropertyCountOutlastsTheObjectsOwn(): void
    {
        $translator = $this->translator();

        $described = $translator->translate(['meta' => ['required', $this->describing(['minProperties' => 5])], 'meta.a' => 'string'], self::class);
        $plain     = $translator->translate(['meta' => ['required'], 'meta.a' => 'string'], self::class);

        self::assertSame(5, $described['properties']['meta']['minProperties']);
        self::assertSame(1, $plain['properties']['meta']['minProperties']);
    }

    /**
     * Test that a rule object's schema on a list's items lands in the conjunct
     * holding them beside the list's own item constraint.
     *
     * @return void
     */
    public function testRuleSchemaOnItemsLandsInTheirConjunct(): void
    {
        $schema = $this->translator()->translate(['items' => ['array', 'in:a,b'], 'items.*' => ['string', $this->describing(['minLength' => 1])]], self::class);

        self::assertSame(['allOf' => [['enum' => ['a', 'b']], ['type' => 'string', 'minLength' => 1]]], $schema['properties']['items']['items']);
    }

    /**
     * Test that a rule object's item count on an array field bounds its object
     * form too.
     *
     * @return void
     */
    public function testRuleSchemaItemCountBoundsTheObjectForm(): void
    {
        self::assertSame(
            ['type' => ['object', 'array'], 'minItems' => 2, 'minProperties' => 2],
            $this->translator()->translate(['tags' => ['array', $this->describing(['minItems' => 2])]], self::class)['properties']['tags'],
        );
    }

    /**
     * Test that a rule object's schema on an index the array rule names lands
     * on its property.
     *
     * @return void
     */
    public function testRuleSchemaOnAnIndexTheArrayRuleNamesLandsOnItsProperty(): void
    {
        $schema = $this->translator()->translate(['tags' => 'array:0,name', 'tags.0' => ['string', $this->describing(['minLength' => 3])]], self::class);

        self::assertSame(['type' => 'string', 'minLength' => 3], $schema['properties']['tags']['properties'][0]);
    }

    /**
     * Test that a rule object's unique items leave an array its children make
     * an object.
     *
     * @return void
     */
    public function testRuleSchemaUniqueItemsLeaveAnArrayMadeAnObject(): void
    {
        self::assertSame(
            ['type' => 'object', 'properties' => ['name' => []], 'required' => ['name']],
            $this->translator()->translate(['meta' => ['array', $this->describing(['uniqueItems' => true])], 'meta.name' => 'required'], self::class)['properties']['meta'],
        );
    }

    /**
     * Test that a rule object on a list's items lands on the values of the
     * object a required key makes of it.
     *
     * @return void
     */
    public function testRuleSchemaOnItemsLandsOnTheValuesOfAnObject(): void
    {
        $schema = $this->translator()->translate(['tags' => 'array|required_array_keys:a', 'tags.*' => ['string', $this->describing(['minLength' => 3])]], self::class);

        self::assertSame(['type' => 'string', 'minLength' => 3], $schema['properties']['tags']['additionalProperties']);
    }

    /**
     * Provide rules whose rule object describes a field the schema prohibits or
     * never documents, with the field and the failure each reports.
     *
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function misplacedRuleSchemaProvider(): iterable
    {
        $prohibited = 'describes a field its rules prohibit.';
        $unplaced   = 'describes no field its rules document.';

        yield 'prohibited field' => [['url' => ['prohibited', new HttpsUrl]], 'url', $prohibited];
        yield 'prohibited items beside an item constraint' => [['urls' => ['array', 'in:a'], 'urls.*' => ['prohibited', new HttpsUrl]], 'urls.*', $prohibited];
        yield 'index of a list' => [['urls' => ['array', 'list'], 'urls.0' => [new HttpsUrl]], 'urls.0', $unplaced];
        yield 'beneath a prohibited field' => [['link' => 'prohibited', 'link.url' => [new HttpsUrl]], 'link.url', $unplaced];
        yield 'key outside an array rule' => [['link' => 'array:name', 'link.url' => ['string', new HttpsUrl]], 'link.url', $unplaced];
    }

    /**
     * Test that a rule object describing a field the schema prohibits or never
     * documents fails, naming the rule, the field and the rules' owner.
     *
     * @param  array<string, mixed>  $rules
     * @param  string  $field
     * @param  string  $failure
     * @return void
     */
    #[DataProvider('misplacedRuleSchemaProvider')]
    public function testMisplacedRuleSchemaFails(array $rules, string $field, string $failure): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf('The schema of the rule [%s] on the field [%s] of %s %s', HttpsUrl::class, $field, self::class, $failure));

        $this->translator()->translate($rules, self::class);
    }

    /**
     * Build a rule object describing the given schema.
     *
     * @param  array<string, mixed>  $schema
     * @return \SineMacula\ApiToolkit\OpenApi\Contracts\DefinesRuleSchema
     */
    private function describing(array $schema): DefinesRuleSchema
    {
        return new readonly class ($schema) implements DefinesRuleSchema {
            /**
             * Constructor.
             *
             * @param  array<string, mixed>  $schema
             */
            public function __construct(

                /** The schema the rule describes. */
                private array $schema,
            ) {}

            /**
             * Return the JSON Schema keywords the rule enforces.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public function ruleSchema(): array
            {
                return $this->schema;
            }
        };
    }

    /**
     * Build a translator over the real normaliser and field builder.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator
     */
    private function translator(): RulesToSchemaTranslator
    {
        return new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder);
    }

    /**
     * Determine whether a translated schema accepts a request body.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $body
     * @return bool
     */
    private function isAcceptedBySchema(array $schema, array $body): bool
    {
        return $this->isPayloadAcceptedBySchema($schema, json_encode((object) $body, JSON_THROW_ON_ERROR));
    }

    /**
     * Determine whether a schema accepts a JSON body as sent.
     *
     * @param  array<string, mixed>  $schema
     * @param  string  $payload
     * @return bool
     */
    private function isPayloadAcceptedBySchema(array $schema, string $payload): bool
    {
        $document = (new SchemaObjectNormaliser)->normalise(['schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', ...$schema]]);
        $compiled = Helper::toJSON($document['schema']);

        self::assertIsObject($compiled);

        return (new SchemaValidator)->validate(json_decode($payload, false, 512, JSON_THROW_ON_ERROR), $compiled)->isValid();
    }
}
