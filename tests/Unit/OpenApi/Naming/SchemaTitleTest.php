<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Naming;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaTitle;
use Tests\Fixtures\OpenApi\OneTimeCodeShape;
use Tests\Fixtures\OpenApi\WidgetShape;

/**
 * Tests for the derivation of a title from a component schema name.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(SchemaTitle::class)]
final class SchemaTitleTest extends TestCase
{
    /**
     * Provide component names and the sentence and title case titles each
     * derives.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function names(): iterable
    {
        yield 'one word' => ['Platform', 'Platform', 'Platform'];
        yield 'pascal case' => ['VerificationMethod', 'Verification method', 'Verification Method'];
        yield 'leading acronym' => ['HTTPStatus', 'HTTP status', 'HTTP Status'];
        yield 'two letter acronym' => ['IOStatus', 'IO status', 'IO Status'];
        yield 'trailing acronym' => ['ChannelSMS', 'Channel SMS', 'Channel SMS'];
        yield 'acronym with a digit' => ['SMS2Channel', 'SMS2 channel', 'SMS2 Channel'];
        yield 'one capital with a digit' => ['PlanV2', 'Plan v2', 'Plan V2'];
        yield 'digit before a word' => ['Tier2Plan', 'Tier2 plan', 'Tier2 Plan'];
        yield 'one capital' => ['X', 'X', 'X'];
        yield 'snake case' => ['user_status', 'User status', 'User Status'];
        yield 'dotted' => ['Billing.Status', 'Billing status', 'Billing Status'];
        yield 'kebab case' => ['api-key', 'Api key', 'Api Key'];
        yield 'spaced' => ['  Billing   Status ', 'Billing status', 'Billing Status'];
        yield 'all capitals' => ['SMS', 'SMS', 'SMS'];
        yield 'empty' => ['', '', ''];
    }

    /**
     * Test that a name derives its sentence and title case titles, keeping
     * acronyms.
     *
     * @param  string  $name
     * @param  string  $sentence
     * @param  string  $title
     * @return void
     */
    #[DataProvider('names')]
    public function testDerivesATitleInEachCase(string $name, string $sentence, string $title): void
    {
        self::assertSame($sentence, SchemaTitle::inSentenceCase($name));
        self::assertSame($title, SchemaTitle::inTitleCase($name));
    }

    /**
     * Test that a class is titled by its attribute, else by its name.
     *
     * @return void
     */
    public function testAClassIsTitledByItsAttributeElseItsName(): void
    {
        self::assertSame('One-time passcode', SchemaTitle::ofClass(OneTimeCodeShape::class, 'OneTimeCodeShape'));
        self::assertSame('Widget Shape', SchemaTitle::ofClass(WidgetShape::class, 'WidgetShape'));
    }
}
