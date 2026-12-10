<?php

declare(strict_types = 1);

namespace Tests\Unit\Support;

use Illuminate\Database\Eloquent\Casts\ArrayObject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Support\PureEnumName;
use Tests\Fixtures\Enums\AccountEvent;
use Tests\Fixtures\Enums\CollidingAccountEvent;
use Tests\Fixtures\Enums\CollidingPlatform;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\UserStatus;
use Tests\TestCase;

/**
 * Tests for the PureEnumName wire-form convention.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PureEnumName::class)]
final class PureEnumNameTest extends TestCase
{
    /** @var string The setting naming the letter case of pure enum values */
    private const string SETTING = 'api-toolkit.enums.pure_case';

    /**
     * Provide cases with their wire name under each letter case.
     *
     * @return iterable<string, array{string, \UnitEnum, string}>
     */
    public static function wireNameProvider(): iterable
    {
        yield 'lower single word' => ['lower', Platform::WEB, 'web'];
        yield 'lower upper snake' => ['lower', Platform::MOBILE_APP, 'mobile_app'];
        yield 'lower pascal' => ['lower', AccountEvent::PasswordReset, 'password_reset'];
        yield 'lower leading acronym' => ['lower', AccountEvent::HTTPError, 'http_error'];
        yield 'lower digits' => ['lower', AccountEvent::Tls13Handshake, 'tls13_handshake'];
        yield 'lower camel' => ['lower', AccountEvent::emailChanged, 'email_changed'];
        yield 'lower upper snake with digits' => ['lower', AccountEvent::B2B_SIGNUP, 'b2b_signup'];
        yield 'upper single word' => ['upper', Platform::WEB, 'WEB'];
        yield 'upper upper snake' => ['upper', Platform::MOBILE_APP, 'MOBILE_APP'];
        yield 'upper pascal' => ['upper', AccountEvent::PasswordReset, 'PASSWORD_RESET'];
        yield 'upper leading acronym' => ['upper', AccountEvent::HTTPError, 'HTTP_ERROR'];
        yield 'upper digits' => ['upper', AccountEvent::Tls13Handshake, 'TLS13_HANDSHAKE'];
        yield 'upper camel' => ['upper', AccountEvent::emailChanged, 'EMAIL_CHANGED'];
        yield 'upper upper snake with digits' => ['upper', AccountEvent::B2B_SIGNUP, 'B2B_SIGNUP'];
    }

    /**
     * Test that a case's wire name is its case name in snake case, in the
     * configured letter case.
     *
     * @param  string  $letterCase
     * @param  \UnitEnum  $case
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('wireNameProvider')]
    public function testOfReturnsTheSnakeCaseNameInTheConfiguredLetterCase(string $letterCase, \UnitEnum $case, string $expected): void
    {
        Config::set(self::SETTING, $letterCase);

        self::assertSame($expected, PureEnumName::of($case));
    }

    /**
     * Test that each wire name resolves back to its own case.
     *
     * @param  string  $letterCase
     * @param  \UnitEnum  $case
     * @param  string  $wireName
     * @return void
     */
    #[DataProvider('wireNameProvider')]
    public function testTryFromResolvesEachWireName(string $letterCase, \UnitEnum $case, string $wireName): void
    {
        Config::set(self::SETTING, $letterCase);

        self::assertSame($case, PureEnumName::tryFrom($case::class, $wireName));
    }

    /**
     * Provide values that name no case in wire form under the letter case.
     *
     * @return iterable<string, array{string, class-string<\UnitEnum>, string}>
     */
    public static function unmatchedValueProvider(): iterable
    {
        yield 'lower given upper case' => ['lower', Platform::class, 'WEB'];
        yield 'lower given mixed case' => ['lower', Platform::class, 'Web'];
        yield 'lower given the declared name' => ['lower', AccountEvent::class, 'PasswordReset'];
        yield 'lower given the name unsnaked' => ['lower', AccountEvent::class, 'passwordreset'];
        yield 'lower given an unknown' => ['lower', Platform::class, 'console'];
        yield 'lower given hyphens' => ['lower', Platform::class, 'mobile-app'];
        yield 'lower given empty' => ['lower', Platform::class, ''];
        yield 'upper given lower case' => ['upper', Platform::class, 'mobile_app'];
        yield 'upper given mixed case' => ['upper', Platform::class, 'Mobile_App'];
        yield 'upper given the declared name' => ['upper', AccountEvent::class, 'PasswordReset'];
        yield 'upper given an unknown' => ['upper', Platform::class, 'CONSOLE'];
        yield 'upper given hyphens' => ['upper', Platform::class, 'MOBILE-APP'];
        yield 'upper given empty' => ['upper', Platform::class, ''];
    }

    /**
     * Test that a value which is not exactly a wire name resolves to no case.
     *
     * @param  string  $letterCase
     * @param  class-string<\UnitEnum>  $enum
     * @param  string  $value
     * @return void
     */
    #[DataProvider('unmatchedValueProvider')]
    public function testTryFromRefusesAValueThatIsNotExactlyAWireName(string $letterCase, string $enum, string $value): void
    {
        Config::set(self::SETTING, $letterCase);

        self::assertNull(PureEnumName::tryFrom($enum, $value));
    }

    /**
     * Test that a letter case changed at runtime is seen on the next call.
     *
     * @return void
     */
    public function testASettingChangedAtRuntimeIsSeenOnTheNextCall(): void
    {
        self::assertSame('web', PureEnumName::of(Platform::WEB));

        Config::set(self::SETTING, 'upper');

        self::assertSame('WEB', PureEnumName::of(Platform::WEB));
        self::assertNull(PureEnumName::tryFrom(Platform::class, 'web'));
    }

    /**
     * Provide cases whose names collide once converted, with the cases named
     * and the wire name they share under each letter case.
     *
     * @return iterable<string, array{string, \UnitEnum, string, string}>
     */
    public static function collisionProvider(): iterable
    {
        yield 'lower over letter case' => ['lower', CollidingPlatform::WEB, 'The cases Web and WEB', 'web'];
        yield 'upper over letter case' => ['upper', CollidingPlatform::WEB, 'The cases Web and WEB', 'WEB'];
        yield 'lower over snake case' => ['lower', CollidingAccountEvent::PASSWORD_RESET, 'The cases PasswordReset and PASSWORD_RESET', 'password_reset'];
        yield 'upper over snake case' => ['upper', CollidingAccountEvent::PASSWORD_RESET, 'The cases PasswordReset and PASSWORD_RESET', 'PASSWORD_RESET'];
    }

    /**
     * Test that reading the wire name of a case fails loud when two cases of
     * its enum share a wire name.
     *
     * @param  string  $letterCase
     * @param  \UnitEnum  $case
     * @param  string  $cases
     * @param  string  $wireName
     * @return void
     */
    #[DataProvider('collisionProvider')]
    public function testOfFailsWhenCaseNamesCollideOnceConverted(string $letterCase, \UnitEnum $case, string $cases, string $wireName): void
    {
        Config::set(self::SETTING, $letterCase);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('%s of %s share the wire name "%s"', $cases, $case::class, $wireName));

        PureEnumName::of($case);
    }

    /**
     * Test that resolving a value fails loud when two cases of its enum share a
     * wire name.
     *
     * @param  string  $letterCase
     * @param  \UnitEnum  $case
     * @param  string  $cases
     * @param  string  $wireName
     * @return void
     */
    #[DataProvider('collisionProvider')]
    public function testTryFromFailsWhenCaseNamesCollideOnceConverted(string $letterCase, \UnitEnum $case, string $cases, string $wireName): void
    {
        Config::set(self::SETTING, $letterCase);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('%s of %s share the wire name "%s"', $cases, $case::class, $wireName));

        PureEnumName::tryFrom($case::class, $wireName);
    }

    /**
     * Provide values holding no pure enum case.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function valueWithoutPureEnumProvider(): iterable
    {
        yield 'a backed enum' => [UserStatus::ACTIVE];
        yield 'a string' => ['WEB'];
        yield 'null' => [null];
    }

    /**
     * Test that encoding leaves a value holding no pure enum case as it is.
     *
     * @param  mixed  $value
     * @return void
     */
    #[DataProvider('valueWithoutPureEnumProvider')]
    public function testEncodeLeavesAValueWithoutAPureEnumAsItIs(mixed $value): void
    {
        self::assertSame($value, PureEnumName::encode($value));
    }

    /**
     * Test that encoding a pure enum case gives its wire name.
     *
     * @return void
     */
    public function testEncodeGivesTheWireNameOfAPureEnumCase(): void
    {
        Config::set(self::SETTING, 'upper');

        self::assertSame('MOBILE_APP', PureEnumName::encode(Platform::MOBILE_APP));
    }

    /**
     * Test that encoding a list gives the wire name of each pure enum case it
     * holds, keeping its type, flags, keys and every other item.
     *
     * @return void
     */
    public function testEncodeGivesTheWireNameOfEachPureEnumCaseInAList(): void
    {
        $items    = ['first' => Platform::WEB, 'second' => Platform::MOBILE_APP, 'third' => UserStatus::BANNED];
        $expected = ['first' => 'web', 'second' => 'mobile_app', 'third' => UserStatus::BANNED];
        $encoded  = PureEnumName::encode(new Collection($items));
        $object   = PureEnumName::encode(new ArrayObject($items, ArrayObject::ARRAY_AS_PROPS));

        self::assertInstanceOf(Collection::class, $encoded);
        self::assertSame($expected, $encoded->all());
        self::assertInstanceOf(ArrayObject::class, $object);
        self::assertSame($expected, $object->getArrayCopy());
        self::assertSame(ArrayObject::ARRAY_AS_PROPS, $object->getFlags());
        self::assertSame($expected, PureEnumName::encode($items));
    }
}
