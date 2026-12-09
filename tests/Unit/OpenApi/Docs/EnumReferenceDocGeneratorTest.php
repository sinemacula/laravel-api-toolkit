<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator;
use SineMacula\ApiToolkit\OpenApi\Docs\Module;
use SineMacula\ApiToolkit\OpenApi\Docs\ModuleSectionGrouper;
use Tests\Fixtures\Enums\Alternate\Tier as AlternateTier;
use Tests\Fixtures\Enums\Delimited;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\OpenApi\MappedModuleResolver;
use Tests\TestCase;

/**
 * Tests for the enum reference documentation generator.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(EnumReferenceDocGenerator::class)]
final class EnumReferenceDocGeneratorTest extends TestCase
{
    /**
     * Test that the generator emits the banner and heading.
     *
     * @return void
     */
    public function testEmitsBannerAndHeading(): void
    {
        $markdown = $this->combinedGenerator()->generate([UserStatus::class]);

        self::assertStringStartsWith('<!-- This file is auto-generated.', $markdown);
        self::assertStringContainsString("\n# Enum Reference\n", $markdown);
        self::assertStringEndsWith("\n", $markdown);
    }

    /**
     * Test that a backed enum emits a subsection with a row per case.
     *
     * @return void
     */
    public function testBackedEnumEmitsSubsectionWithBackingValues(): void
    {
        $markdown = $this->combinedGenerator()->generate([UserStatus::class]);

        self::assertStringContainsString("\n\n## UserStatus\n\n| Name | Value |\n| --- | --- |\n", $markdown);
        self::assertStringContainsString('| ACTIVE | `active` |', $markdown);
        self::assertStringContainsString('| BANNED | `banned` |', $markdown);
    }

    /**
     * Test that an int-backed enum renders its integer backing values.
     *
     * @return void
     */
    public function testIntBackedEnumRendersIntegerValues(): void
    {
        $markdown = $this->combinedGenerator()->generate([UserLevel::class]);

        self::assertStringContainsString('| BRONZE | `1` |', $markdown);
        self::assertStringContainsString('| GOLD | `3` |', $markdown);
    }

    /**
     * Test that a pure enum renders each case's lowercase name.
     *
     * @return void
     */
    public function testPureEnumRendersLowercaseNameAsValue(): void
    {
        $markdown = $this->combinedGenerator()->generate([DocumentFormat::class]);

        self::assertStringContainsString('| PDF | `pdf` |', $markdown);
        self::assertStringContainsString('| HTML | `html` |', $markdown);
    }

    /**
     * Test that a pure enum renders each case's upper case wire name when pure
     * enum values are configured in upper case.
     *
     * @return void
     */
    public function testPureEnumRendersUpperCaseNameAsValueUnderUpper(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        $markdown = $this->combinedGenerator()->generate([DocumentFormat::class]);

        self::assertStringContainsString('| PDF | `PDF` |', $markdown);
        self::assertStringContainsString('| HTML | `HTML` |', $markdown);
    }

    /**
     * Test that values carrying backticks or pipes render as intact code spans
     * and an empty value as a plain marker.
     *
     * @return void
     */
    public function testValuesKeepDelimitersIntact(): void
    {
        $markdown = $this->combinedGenerator()->generate([Delimited::class]);

        self::assertStringEndsWith(
            "\n\n## Delimited\n\n| Name | Value |\n| --- | --- |\n"
            . "| TICKED | ``a`b`` |\n"
            . "| LEADING | `` `a `` |\n"
            . "| PIPED | `a\\|b` |\n"
            . "| EMPTY | (empty string) |\n",
            $markdown,
        );
    }

    /**
     * Test that the heading uses the component-name override.
     *
     * @return void
     */
    public function testHeadingUsesSchemaNameOverride(): void
    {
        $markdown = $this->combinedGenerator()->generate([AlternateTier::class]);

        self::assertStringContainsString("## AlternateTier\n", $markdown);
    }

    /**
     * Test that enums are ordered by component name regardless of input order.
     *
     * @return void
     */
    public function testOrdersEnumsByComponentName(): void
    {
        $markdown = $this->combinedGenerator()->generate([
            UserStatus::class,
            AlternateTier::class,
            DocumentFormat::class,
        ]);

        $alternate = strpos($markdown, '## AlternateTier');
        $document  = strpos($markdown, '## DocumentFormat');
        $status    = strpos($markdown, '## UserStatus');

        self::assertIsInt($alternate);
        self::assertIsInt($document);
        self::assertIsInt($status);
        self::assertLessThan($document, $alternate);
        self::assertLessThan($status, $document);
    }

    /**
     * Test that a flat reference renders one H2 per enum and no modules.
     *
     * @return void
     */
    public function testCombinedOutputUsesEnumLevelHeadingsOnly(): void
    {
        $markdown = $this->combinedGenerator()->generate([UserStatus::class]);

        self::assertStringContainsString("## UserStatus\n", $markdown);
        self::assertStringNotContainsString('### ', $markdown);
    }

    /**
     * Test that a modular reference renders shared first, then sorted modules.
     *
     * @return void
     */
    public function testGroupedOutputRendersCommonThenModuleHeadingsWithEnumSubsections(): void
    {
        $markdown = $this->groupedGenerator()->generate([
            DocumentFormat::class,
            UserStatus::class,
            UserLevel::class,
        ]);

        $common   = strpos($markdown, '## Common');
        $account  = strpos($markdown, '## Account');
        $billing  = strpos($markdown, '## Billing');
        $document = strpos($markdown, '### DocumentFormat');
        $status   = strpos($markdown, '### UserStatus');

        self::assertIsInt($common);
        self::assertIsInt($account);
        self::assertIsInt($billing);
        self::assertIsInt($document);
        self::assertIsInt($status);
        self::assertLessThan($account, $common);
        self::assertLessThan($billing, $account);
    }

    /**
     * Test that a reference without shared enums omits the Common section.
     *
     * @return void
     */
    public function testGroupedOutputOmitsCommonWhenNoSharedEnums(): void
    {
        $markdown = $this->groupedGenerator()->generate([UserStatus::class]);

        self::assertStringNotContainsString('## Common', $markdown);
        self::assertStringContainsString("## Account\n", $markdown);
        self::assertStringContainsString('### UserStatus', $markdown);
    }

    /**
     * Test that an empty reference still renders the banner and heading.
     *
     * @return void
     */
    public function testEmptyReferenceRendersHeadingOnly(): void
    {
        $markdown = $this->combinedGenerator()->generate([]);

        self::assertStringContainsString("\n# Enum Reference\n", $markdown);
        self::assertStringNotContainsString('## ', $markdown);
    }

    /**
     * Build a generator whose grouper resolves no module.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator
     */
    private function combinedGenerator(): EnumReferenceDocGenerator
    {
        return new EnumReferenceDocGenerator(new ModuleSectionGrouper(new MappedModuleResolver));
    }

    /**
     * Build a generator whose grouper maps the fixture enums to modules.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator
     */
    private function groupedGenerator(): EnumReferenceDocGenerator
    {
        return new EnumReferenceDocGenerator(new ModuleSectionGrouper(new MappedModuleResolver([
            UserStatus::class => new Module('App\Account', 'Account'),
            UserLevel::class  => new Module('App\Billing', 'Billing'),
        ])));
    }
}
