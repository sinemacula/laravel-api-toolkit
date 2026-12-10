<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Naming;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaTitle;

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
     * Provide component names and the title each derives.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'one word' => ['Platform', 'Platform'];
        yield 'pascal case' => ['VerificationMethod', 'Verification method'];
        yield 'leading acronym' => ['HTTPStatus', 'HTTP status'];
        yield 'two letter acronym' => ['IOStatus', 'IO status'];
        yield 'trailing acronym' => ['ChannelSMS', 'Channel SMS'];
        yield 'acronym with a digit' => ['SMS2Channel', 'SMS2 channel'];
        yield 'one capital with a digit' => ['PlanV2', 'Plan v2'];
        yield 'digit before a word' => ['Tier2Plan', 'Tier2 plan'];
        yield 'one capital' => ['X', 'X'];
        yield 'snake case' => ['user_status', 'User status'];
        yield 'dotted' => ['Billing.Status', 'Billing status'];
        yield 'kebab case' => ['api-key', 'Api key'];
        yield 'spaced' => ['  Billing   Status ', 'Billing status'];
        yield 'all capitals' => ['SMS', 'SMS'];
        yield 'empty' => ['', ''];
    }

    /**
     * Test that a name derives its sentence case title, keeping acronyms.
     *
     * @param  string  $name
     * @param  string  $title
     * @return void
     */
    #[DataProvider('names')]
    public function testDerivesTheSentenceCaseTitle(string $name, string $title): void
    {
        self::assertSame($title, SchemaTitle::fromName($name));
    }
}
