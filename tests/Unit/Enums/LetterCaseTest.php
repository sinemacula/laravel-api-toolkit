<?php

declare(strict_types = 1);

namespace Tests\Unit\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Enums\LetterCase;

/**
 * Tests for the LetterCase enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(LetterCase::class)]
final class LetterCaseTest extends TestCase
{
    /**
     * Provide names with what each letter case makes of them.
     *
     * @return iterable<string, array{\SineMacula\ApiToolkit\Enums\LetterCase, string, string}>
     */
    public static function nameProvider(): iterable
    {
        yield 'lower of upper snake' => [LetterCase::LOWER, 'MOBILE_APP', 'mobile_app'];
        yield 'lower of camel' => [LetterCase::LOWER, 'mobileApp', 'mobileapp'];
        yield 'lower keeps digits and underscores' => [LetterCase::LOWER, 'Web2_X', 'web2_x'];
        yield 'upper of lower snake' => [LetterCase::UPPER, 'mobile_app', 'MOBILE_APP'];
        yield 'upper of camel' => [LetterCase::UPPER, 'mobileApp', 'MOBILEAPP'];
        yield 'upper keeps digits and underscores' => [LetterCase::UPPER, 'Web2_x', 'WEB2_X'];
    }

    /**
     * Test that a letter case changes only the case of the name's letters.
     *
     * @param  \SineMacula\ApiToolkit\Enums\LetterCase  $letterCase
     * @param  string  $name
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('nameProvider')]
    public function testApplyChangesOnlyTheCaseOfTheLetters(LetterCase $letterCase, string $name, string $expected): void
    {
        self::assertSame($expected, $letterCase->apply($name));
    }

    /**
     * Test that each case carries the value its setting is written as.
     *
     * @return void
     */
    public function testCasesCarryTheirSettingValues(): void
    {
        self::assertSame(['lower', 'upper'], array_column(LetterCase::cases(), 'value'));
    }
}
