<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeWith;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\Url;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesRuleSchema;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemaToken;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Rules\RequiredFromVersion;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Enums\Escaped;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\Punctuation;
use Tests\Fixtures\Enums\SerialisedStatus;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\OpenApi\HttpsUrl;
use Tests\TestCase;

/**
 * Tests for the rule normaliser.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RuleNormaliser::class)]
final class RuleNormaliserTest extends TestCase
{
    /**
     * Test that a pipe-delimited string splits into its tokens.
     *
     * @return void
     */
    public function testPipeStringSplitsIntoTokens(): void
    {
        self::assertSame(['required', 'string'], (new RuleNormaliser)->normalise('required|string'));
    }

    /**
     * Test that empty pipe segments are dropped.
     *
     * @return void
     */
    public function testEmptyPipeSegmentsAreDropped(): void
    {
        self::assertSame(['a', 'b'], (new RuleNormaliser)->normalise('a||b'));
    }

    /**
     * Test that an array element carrying a pipe stays one rule.
     *
     * @return void
     */
    public function testArrayElementIsNotSplitOnPipes(): void
    {
        self::assertSame(['required', 'regex:/^(a|b)$/'], (new RuleNormaliser)->normalise(['required', 'regex:/^(a|b)$/']));
    }

    /**
     * Test that an empty string array element is dropped.
     *
     * @return void
     */
    public function testEmptyArrayElementIsDropped(): void
    {
        self::assertSame(['required', 'string'], (new RuleNormaliser)->normalise(['required', '', 'string']));
    }

    /**
     * Test that an Enum rule expands to an enum-class token.
     *
     * @return void
     */
    public function testEnumObjectExpandsToEnumClassToken(): void
    {
        self::assertSame(['enum-class:' . UserStatus::class], (new RuleNormaliser)->normalise([Rule::enum(UserStatus::class)]));
    }

    /**
     * Test that a field required from an API version is required in the
     * documents of that version and every newer one, and optional before.
     *
     * @return void
     */
    public function testRequiredFromVersionFollowsTheVersionInEffect(): void
    {
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01'], ['date' => '2028-01-01']]);

        $rules      = [new RequiredFromVersion('2027-01-01'), 'string'];
        $normaliser = new RuleNormaliser;

        self::assertSame(['string'], ApiVersion::using('2026-01-01', static fn (): array => $normaliser->normalise($rules)));
        self::assertSame(['required', 'string'], ApiVersion::using('2027-01-01', static fn (): array => $normaliser->normalise($rules)));
        self::assertSame(['required'], ApiVersion::using('2028-01-01', static fn (): array => $normaliser->normalise(new RequiredFromVersion('2027-01-01'))));

        $this->expectException(\LogicException::class);

        $normaliser->normalise($rules);
    }

    /**
     * Test that a narrowed string-backed Enum names its class beside the values
     * it accepts.
     *
     * @return void
     */
    public function testNarrowedStringBackedEnumExpandsToTheValuesItAccepts(): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame(
            ['string', 'enum-class:' . UserStatus::class, 'enum-values:["active","banned"]'],
            $normaliser->normalise(Rule::enum(UserStatus::class)->only([UserStatus::BANNED, UserStatus::ACTIVE])),
        );
        self::assertSame(
            ['string', 'enum-class:' . UserStatus::class, 'enum-values:["active","inactive"]'],
            $normaliser->normalise(Rule::enum(UserStatus::class)->except(UserStatus::BANNED)),
        );
    }

    /**
     * Test that a narrowed int-backed Enum lists its values as integers.
     *
     * @return void
     */
    public function testNarrowedIntBackedEnumExpandsToTheValuesItAccepts(): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame(['integer', 'enum-class:' . UserLevel::class, 'enum-values:[3]'], $normaliser->normalise(Rule::enum(UserLevel::class)->only(UserLevel::GOLD)));
        self::assertSame(['integer', 'enum-class:' . Magnitude::class, 'enum-values:[1,-3]'], $normaliser->normalise(Rule::enum(Magnitude::class)->except(Magnitude::ZERO)));
    }

    /**
     * Test that a narrowed Enum lists awkward values exactly.
     *
     * @return void
     */
    public function testNarrowedEnumListsValuesExactly(): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame(
            ['string', 'enum-class:' . Punctuation::class, 'enum-values:["a,b","say \"hi\""]'],
            $normaliser->normalise(Rule::enum(Punctuation::class)->except(Punctuation::PLAIN)),
        );
        self::assertSame(['string', 'enum-class:' . Escaped::class, 'enum-values:["dir\\\"]'], $normaliser->normalise(Rule::enum(Escaped::class)->only(Escaped::TRAILING)));
    }

    /**
     * Test that a narrowed Enum lists its backing values, not serialised ones.
     *
     * @return void
     */
    public function testNarrowedEnumListsBackingValuesNotItsSerialisedForm(): void
    {
        self::assertSame(
            ['string', 'enum-class:' . SerialisedStatus::class, 'enum-values:["active"]'],
            (new RuleNormaliser)->normalise(Rule::enum(SerialisedStatus::class)->only(SerialisedStatus::ACTIVE)),
        );
    }

    /**
     * Test that an Enum narrowed to no case lists no values.
     *
     * @return void
     */
    public function testEnumNarrowedToNoCaseExpandsToAnEmptyList(): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame(['string', 'enum-class:' . UserStatus::class, 'enum-values:[]'], $normaliser->normalise(Rule::enum(UserStatus::class)->except(UserStatus::cases())));
        self::assertSame(['integer', 'enum-class:' . UserLevel::class, 'enum-values:[]'], $normaliser->normalise(Rule::enum(UserLevel::class)->only(UserStatus::ACTIVE)));
        self::assertSame(['string', 'enum-class:' . Platform::class, 'enum-values:[]'], $normaliser->normalise((new PureEnum(Platform::class))->except(Platform::cases())));
    }

    /**
     * Test that only() wins when an Enum has both only() and except().
     *
     * @return void
     */
    public function testEnumOnlyTakesPrecedenceOverExcept(): void
    {
        $rule = Rule::enum(UserStatus::class)->only([UserStatus::ACTIVE, UserStatus::BANNED])->except(UserStatus::ACTIVE);

        self::assertSame(['string', 'enum-class:' . UserStatus::class, 'enum-values:["active","banned"]'], (new RuleNormaliser)->normalise($rule));
    }

    /**
     * Test that an Enum still admitting every case references the component.
     *
     * @return void
     */
    public function testEnumNarrowingAdmittingEveryCaseExpandsToEnumClassToken(): void
    {
        $normaliser = new RuleNormaliser;
        $expected   = ['enum-class:' . UserStatus::class];

        self::assertSame($expected, $normaliser->normalise(Rule::enum(UserStatus::class)->only(UserStatus::cases())));
        self::assertSame($expected, $normaliser->normalise(Rule::enum(UserStatus::class)->except([])));
        self::assertSame($expected, $normaliser->normalise(Rule::enum(UserStatus::class)->except(UserLevel::GOLD)));
    }

    /**
     * Test that a narrowed Enum over a pure enum references the component.
     *
     * @return void
     */
    public function testNarrowedEnumOverPureEnumExpandsToEnumClassToken(): void
    {
        self::assertSame(['enum-class:' . DocumentFormat::class], (new RuleNormaliser)->normalise(Rule::enum(DocumentFormat::class)->only(DocumentFormat::PDF)));
    }

    /**
     * Test that an unreadable only() or except() references the component.
     *
     * @return void
     */
    public function testEnumWithUnreadableNarrowingExpandsToEnumClassToken(): void
    {
        $normaliser = new RuleNormaliser;
        $expected   = ['enum-class:' . UserStatus::class];

        foreach (['only', 'except'] as $property) {
            $rule = Rule::enum(UserStatus::class);

            (new \ReflectionProperty($rule, $property))->setValue($rule, UserStatus::ACTIVE);

            self::assertSame($expected, $normaliser->normalise($rule));
        }
    }

    /**
     * Test that an In rule expands to its quoted in token.
     *
     * @return void
     */
    public function testInObjectExpandsToQuotedInToken(): void
    {
        self::assertSame(['required', 'in:"a","b"'], (new RuleNormaliser)->normalise(['required', Rule::in(['a', 'b'])]));
    }

    /**
     * Test that an In rule's token is not split on a pipe in a value.
     *
     * @return void
     */
    public function testInObjectTokenIsNotSplitOnPipes(): void
    {
        self::assertSame(['in:"a|b"'], (new RuleNormaliser)->normalise(Rule::in(['a|b'])));
    }

    /**
     * Provide framework rule objects with the tokens the validator reads from
     * them.
     *
     * @return iterable<string, array{0: object, 1: list<string>}>
     */
    public static function frameworkRuleProvider(): iterable
    {
        $stringable = new class implements \Stringable {
            /**
             * Convert the parameter to its string form.
             *
             * @return string
             */
            #[\Override]
            public function __toString(): string
            {
                return 'other';
            }
        };

        yield from [
            'array'                  => [Rule::array(['a', 'b'])->min(1), ['array:a,b', 'min:1']],
            'date'                   => [Rule::date()->afterToday(), ['date', 'after:today']],
            'numeric'                => [Rule::numeric()->integer()->min(1)->max(10), ['numeric', 'integer', 'min:1', 'max:10']],
            'string'                 => [Rule::string()->alpha(true)->max(5), ['string', 'alpha:ascii', 'max:5']],
            'not in'                 => [Rule::notIn(['a', 'b|c']), ['not_in:"a","b|c"']],
            'regex'                  => [Rule::regex('/a|b/'), ['regex:/a|b/']],
            'ip address'             => [Rule::ip()->version(6), ['ipv6']],
            'url'                    => [Rule::url(), ['url']],
            'url protocols'          => [Rule::url()->protocols(['http', 'https']), ['url:http,https']],
            'uuid version'           => [Rule::uuid()->version(4), ['uuid:4']],
            'distinct'               => [Rule::distinct()->ignoreCase(), ['distinct:ignore_case']],
            'confirmed'              => [Rule::confirmed()->customField('repeat'), ['confirmed:repeat']],
            'required with'          => [Rule::requiredWith('a'), ['required_with:a']],
            'required with all'      => [Rule::requiredWithAll(['a', 'b']), ['required_with_all:a,b']],
            'required without'       => [Rule::requiredWithout('a'), ['required_without:a']],
            'required without all'   => [Rule::requiredWithoutAll(['a', 'b']), ['required_without_all:a,b']],
            'required if accepted'   => [Rule::requiredIfAccepted('a'), ['required_if_accepted:a']],
            'required if declined'   => [Rule::requiredIfDeclined('a'), ['required_if_declined:a']],
            'prohibited if accepted' => [Rule::prohibitedIfAccepted('a'), ['prohibited_if_accepted:a']],
            'prohibited if declined' => [Rule::prohibitedIfDeclined('a'), ['prohibited_if_declined:a']],
            'present if'             => [Rule::presentIf('a', [null, true, 'b,c']), ['present_if:a,null,true,"b,c"']],
            'present unless'         => [Rule::presentUnless('a', 'b'), ['present_unless:a,b']],
            'present with'           => [Rule::presentWith(['a', 'b']), ['present_with:a,b']],
            'present with all'       => [Rule::presentWithAll(['a', 'b']), ['present_with_all:a,b']],
            'missing if'             => [Rule::missingIf('a', false), ['missing_if:a,false']],
            'missing unless'         => [Rule::missingUnless('a', 'b'), ['missing_unless:a,b']],
            'missing with'           => [Rule::missingWith('a'), ['missing_with:a']],
            'missing with all'       => [Rule::missingWithAll(['a', 'b']), ['missing_with_all:a,b']],
            'exclude with'           => [Rule::excludeWith('a'), ['exclude_with:a']],
            'exclude without'        => [Rule::excludeWithout('b'), ['exclude_without:b']],
            'quoted parameters'      => [Rule::requiredWith(['a"b', 'c,d', 'e']), ['required_with:"a""b","c,d",e']],
            'stringable parameter'   => [Rule::requiredWith([$stringable, 7]), ['required_with:other,7']],
            'unreadable parameter'   => [Rule::requiredWith([['a']]), ['required_with:']],
            'file'                   => [File::types(['pdf'])->max(2048), ['file']],
            'image file'             => [File::image(), ['file', 'image']],
            'email'                  => [Rule::email(), ['email']],
        ];
    }

    /**
     * Test that a framework rule object expands to the tokens the validator
     * reads.
     *
     * @param  object  $rule
     * @param  list<string>  $expected
     * @return void
     */
    #[DataProvider('frameworkRuleProvider')]
    public function testFrameworkRuleObjectExpandsAsTheValidatorReadsIt(object $rule, array $expected): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame($expected, $normaliser->normalise($rule));
        self::assertSame(['required', ...$expected], $normaliser->normalise(['required', $rule]));
    }

    /**
     * Test that a rule deciding at request time yields no tokens without
     * evaluating its condition.
     *
     * @return void
     */
    public function testRequestTimeRuleYieldsNoTokensWithoutEvaluatingItsCondition(): void
    {
        $condition = static function (): bool {
            self::fail('The rule condition was evaluated.');
        };

        $tokens = (new RuleNormaliser)->normalise([
            Rule::requiredIf($condition),
            Rule::requiredUnless($condition),
            Rule::prohibitedIf($condition),
            Rule::prohibitedUnless($condition),
            Rule::when($condition, ['required']),
        ]);

        self::assertSame([], $tokens);
    }

    /**
     * Provide conditional rule objects with a literal condition and the tokens
     * the validator reads from them.
     *
     * @return iterable<string, array{0: object, 1: list<string>}>
     */
    public static function literalConditionProvider(): iterable
    {
        yield from [
            'required if true'        => [Rule::requiredIf(true), ['required']],
            'required if false'       => [Rule::requiredIf(false), []],
            'required unless false'   => [Rule::requiredUnless(false), ['required']],
            'required unless true'    => [Rule::requiredUnless(true), []],
            'prohibited if true'      => [Rule::prohibitedIf(true), ['prohibited']],
            'prohibited if false'     => [Rule::prohibitedIf(false), []],
            'prohibited unless false' => [Rule::prohibitedUnless(false), ['prohibited']],
            'prohibited unless true'  => [Rule::prohibitedUnless(true), []],
            'exclude if true'         => [Rule::excludeIf(true), ['exclude']],
            'exclude if false'        => [Rule::excludeIf(false), []],
            'exclude unless false'    => [Rule::excludeUnless(false), ['exclude']],
            'exclude unless true'     => [Rule::excludeUnless(true), []],
        ];
    }

    /**
     * Test that a conditional rule object with a literal condition expands to
     * its rule when the condition applies it, and to nothing otherwise.
     *
     * @param  object  $rule
     * @param  list<string>  $expected
     * @return void
     */
    #[DataProvider('literalConditionProvider')]
    public function testLiteralConditionRuleObjectExpandsAsTheValidatorReadsIt(object $rule, array $expected): void
    {
        self::assertSame(['string', ...$expected], (new RuleNormaliser)->normalise(['string', $rule]));
    }

    /**
     * Test that a subclassed conditional rule object is read as any other
     * object, whatever its condition.
     *
     * @return void
     */
    public function testSubclassedConditionalRuleIsReadAsAnyOtherObject(): void
    {
        $tokens = (new RuleNormaliser)->normalise([
            new class (true) extends RequiredIf {},
            new class (true) extends ExcludeIf {},
        ]);

        self::assertSame(['exclude_if'], $tokens);
    }

    /**
     * Test that a conditional exclude rule yields its rule name without
     * evaluating its condition.
     *
     * @return void
     */
    public function testConditionalExcludeRuleYieldsItsNameWithoutEvaluatingItsCondition(): void
    {
        $condition = static function (): bool {
            self::fail('The rule condition was evaluated.');
        };

        $tokens = (new RuleNormaliser)->normalise([Rule::excludeIf($condition), Rule::excludeUnless($condition)]);

        self::assertSame(['exclude_if', 'exclude_unless'], $tokens);
    }

    /**
     * Test that a rule object of any other class is dropped without being
     * called.
     *
     * @return void
     */
    public function testOtherRuleObjectIsDroppedWithoutBeingCalled(): void
    {
        $subclass = new class extends Url {
            /**
             * Fail the test when the rule is read.
             *
             * @return array<int, mixed>
             */
            #[\Override]
            public function toArray(): array
            {
                Assert::fail('The rule subclass was called.');
            }
        };

        $application = new class implements ParameterizedRule {
            /**
             * Fail the test when the rule is read.
             *
             * @return array<int, mixed>
             */
            #[\Override]
            public function toArray(): array
            {
                Assert::fail('The application rule was called.');
            }

            /**
             * Fail the test when the rule is read.
             *
             * @return string
             */
            #[\Override]
            public function __toString(): string
            {
                Assert::fail('The application rule was called.');
            }
        };

        self::assertSame(['string'], (new RuleNormaliser)->normalise(['string', $subclass, $application, Rule::acceptedIf('terms', 'yes')]));
    }

    /**
     * Test that a subclassed exclude rule still marks the field excludable.
     *
     * @return void
     */
    public function testSubclassedExcludeRuleExpandsToItsRuleName(): void
    {
        $rule = new class ('a') extends ExcludeWith {};

        self::assertSame(['exclude_with'], (new RuleNormaliser)->normalise($rule));
    }

    /**
     * Test that a PureEnum rule expands to the same enum-class token.
     *
     * @return void
     */
    public function testPureEnumObjectExpandsToEnumClassToken(): void
    {
        self::assertSame(['nullable', 'enum-class:' . Platform::class], (new RuleNormaliser)->normalise(['nullable', new PureEnum(Platform::class)]));
    }

    /**
     * Test that a narrowed PureEnum names its class beside its accepted names.
     *
     * @return void
     */
    public function testNarrowedPureEnumExpandsToTheNamesItAccepts(): void
    {
        $normaliser = new RuleNormaliser;

        self::assertSame(
            ['string', 'enum-class:' . Platform::class, 'enum-values:["web","desktop"]'],
            $normaliser->normalise((new PureEnum(Platform::class))->only([Platform::DESKTOP, Platform::WEB])),
        );
        self::assertSame(
            ['string', 'enum-class:' . Platform::class, 'enum-values:["mobile_app","desktop"]'],
            $normaliser->normalise((new PureEnum(Platform::class))->except(Platform::WEB)),
        );
    }

    /**
     * Test that a narrowed PureEnum lists upper case names when pure enum
     * values are configured in upper case.
     *
     * @return void
     */
    public function testNarrowedPureEnumListsUpperCaseNamesUnderUpper(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        self::assertSame(
            ['string', 'enum-class:' . Platform::class, 'enum-values:["MOBILE_APP","DESKTOP"]'],
            (new RuleNormaliser)->normalise((new PureEnum(Platform::class))->except(Platform::WEB)),
        );
    }

    /**
     * Test that a PureEnum naming every case references the component.
     *
     * @return void
     */
    public function testPureEnumOnlyNamingEveryCaseExpandsToEnumClassToken(): void
    {
        self::assertSame(['enum-class:' . Platform::class], (new RuleNormaliser)->normalise((new PureEnum(Platform::class))->only(Platform::cases())));
    }

    /**
     * Test that a Password rule expands to a string and its minimum.
     *
     * @return void
     */
    public function testPasswordObjectExpandsToStringWithMinimum(): void
    {
        self::assertSame(['string', 'min:8'], (new RuleNormaliser)->normalise([Password::defaults()]));
    }

    /**
     * Test that an exclude rule object that never excludes yields nothing, and
     * any other its rule.
     *
     * @return void
     */
    public function testExcludeRuleObjectsExpandToTheirRules(): void
    {
        $tokens = (new RuleNormaliser)->normalise([
            Rule::excludeIf(false),
            Rule::excludeUnless(true),
            Rule::excludeWith('a'),
            Rule::excludeWithout('b'),
        ]);

        self::assertSame(['exclude_with:a', 'exclude_without:b'], $tokens);
    }

    /**
     * Test that an unwrapped object definition is expanded.
     *
     * @return void
     */
    public function testObjectDefinitionIsExpandedDirectly(): void
    {
        self::assertSame(['enum-class:' . UserStatus::class], (new RuleNormaliser)->normalise(Rule::enum(UserStatus::class)));
    }

    /**
     * Test that an Enum over a non-enum class yields no tokens.
     *
     * @return void
     */
    public function testEnumWithNonEnumTypeYieldsNoTokens(): void
    {
        self::assertSame([], (new RuleNormaliser)->normalise(Rule::enum(\stdClass::class)));
    }

    /**
     * Test that a zero-minimum Password yields only a string token.
     *
     * @return void
     */
    public function testPasswordWithZeroMinimumYieldsOnlyString(): void
    {
        $rule = Password::min(1);

        (new \ReflectionProperty($rule, 'min'))->setValue($rule, 0);

        self::assertSame(['string'], (new RuleNormaliser)->normalise($rule));
    }

    /**
     * Test that a mixed array of tokens and objects is flattened in order.
     *
     * @return void
     */
    public function testMixedArrayFlattensTokensAndObjects(): void
    {
        $tokens = (new RuleNormaliser)->normalise(['required', Password::defaults(), 'confirmed']);

        self::assertSame(['required', 'string', 'min:8', 'confirmed'], $tokens);
    }

    /**
     * Test that an unrecognised rule object is dropped.
     *
     * @return void
     */
    public function testUnrecognisedObjectIsDropped(): void
    {
        $tokens = (new RuleNormaliser)->normalise(['string', new \stdClass]);

        self::assertSame(['string'], $tokens);
    }

    /**
     * Test that a rule object describing its schema yields a token carrying it,
     * alone or among the field's other rules.
     *
     * @return void
     */
    public function testRuleObjectDescribingItsSchemaYieldsItsToken(): void
    {
        $token = (new RuleSchemaToken)->token(HttpsUrl::class, (new HttpsUrl)->ruleSchema());

        self::assertSame([$token], (new RuleNormaliser)->normalise(new HttpsUrl));
        self::assertSame(['required', $token, 'string'], (new RuleNormaliser)->normalise(['required', new HttpsUrl, 'string']));
    }

    /**
     * Test that a framework rule object's subclass describing its schema keeps
     * the tokens of the rule it extends.
     *
     * @return void
     */
    public function testSubclassedFrameworkRuleDescribingItsSchemaKeepsItsTokens(): void
    {
        $rule = new class (8) extends Password implements DefinesRuleSchema {
            /**
             * Return the JSON Schema keywords the rule enforces.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public function ruleSchema(): array
            {
                return ['maxLength' => 64];
            }
        };

        self::assertSame(['string', 'min:8', (new RuleSchemaToken)->token($rule::class, ['maxLength' => 64])], (new RuleNormaliser)->normalise($rule));
    }

    /**
     * Test that a scalar non-string definition yields no tokens.
     *
     * @return void
     */
    public function testScalarDefinitionYieldsNoTokens(): void
    {
        self::assertSame([], (new RuleNormaliser)->normalise(5));
    }
}
