<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Rules;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\RequiredIf;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Rules\RequiredFromVersion;
use Tests\TestCase;

/**
 * Tests for the rule requiring a field from an API version on.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequiredFromVersion::class)]
final class RequiredFromVersionTest extends TestCase
{
    /**
     * Set up three published versions.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01'], ['date' => '2027-03-01']]);
    }

    /**
     * Provide each version with whether the field is required on it.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function versionProvider(): iterable
    {
        yield 'before' => ['2026-01-01', false];
        yield 'on' => ['2027-01-01', true];
        yield 'after' => ['2027-03-01', true];
    }

    /**
     * Test that the field is required on its version and every newer one, and
     * optional before.
     *
     * @param  string  $date
     * @param  bool  $required
     * @return void
     */
    #[DataProvider('versionProvider')]
    public function testFieldIsRequiredFromItsVersionOn(string $date, bool $required): void
    {
        $fails = ApiVersion::using($date, static fn (): bool => Validator::make([], ['phone' => [new RequiredFromVersion('2027-01-01')]])->fails());

        self::assertSame($required, $fails);
    }

    /**
     * Test that the rule fails to validate outside a versioned context rather
     * than guess.
     *
     * @return void
     */
    public function testRuleFailsOutsideAVersionedContext(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No API version is in effect; set one with ApiVersion::using().');

        Validator::make([], ['phone' => [new RequiredFromVersion('2027-01-01')]])->fails();
    }

    /**
     * Provide the rules of a key, with whether they hold one requiring it from
     * an API version.
     *
     * @return iterable<string, array{\Closure(): mixed, bool}>
     */
    public static function rulesProvider(): iterable
    {
        yield 'a lone rule' => [static fn (): RequiredFromVersion => new RequiredFromVersion('2027-01-01'), true];
        yield 'a list holding one' => [static fn (): array => ['string', new RequiredFromVersion('2027-01-01')], true];
        yield 'a list holding none' => [static fn (): array => ['required', new RequiredIf(true)], false];
        yield 'a pipe string' => [static fn (): string => 'required|string', false];
        yield 'none' => [static fn (): null => null, false];
    }

    /**
     * Test that the rules of a key are found to hold one requiring it from an
     * API version, whether listed or alone.
     *
     * @param  \Closure(): mixed  $rules
     * @param  bool  $held
     * @return void
     */
    #[DataProvider('rulesProvider')]
    public function testRuleIsFoundAmongAKeysRules(\Closure $rules, bool $held): void
    {
        self::assertSame($held, RequiredFromVersion::isAmong($rules()));
    }

    /**
     * Test that a rule naming an unpublished version fails when declared.
     *
     * @return void
     */
    public function testUnpublishedVersionFailsWhenDeclared(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No API version is published as [2027-02-01].');

        new RequiredFromVersion('2027-02-01');
    }
}
