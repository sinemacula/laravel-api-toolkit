<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Schema\ValuePresenceRules;
use Tests\TestCase;

/**
 * Tests for the value presence rule table.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ValuePresenceRules::class)]
final class ValuePresenceRulesTest extends TestCase
{
    /**
     * Provide each rule on another field's value with how it governs its field.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: int}>
     */
    public static function ruleProvider(): iterable
    {
        yield from [
            'required_if'            => ['required_if', 'required', 'then', 'sent', 2],
            'required_unless'        => ['required_unless', 'required', 'else', 'values', 2],
            'present_if'             => ['present_if', 'required', 'then', 'values', 2],
            'present_unless'         => ['present_unless', 'required', 'else', 'values', 2],
            'prohibited_if'          => ['prohibited_if', 'prohibited', 'then', 'values', 2],
            'prohibited_unless'      => ['prohibited_unless', 'prohibited', 'else', 'values', 2],
            'missing_if'             => ['missing_if', 'prohibited', 'then', 'values', 2],
            'missing_unless'         => ['missing_unless', 'prohibited', 'else', 'values', 2],
            'required_if_accepted'   => ['required_if_accepted', 'required', 'then', 'accepted', 1],
            'required_if_declined'   => ['required_if_declined', 'required', 'then', 'declined', 1],
            'prohibited_if_accepted' => ['prohibited_if_accepted', 'prohibited', 'then', 'accepted', 1],
            'prohibited_if_declined' => ['prohibited_if_declined', 'prohibited', 'then', 'declined', 1],
        ];
    }

    /**
     * Test that each rule names its effect, branch, comparison and the number
     * of arguments it needs.
     *
     * @param  string  $rule
     * @param  string  $effect
     * @param  string  $branch
     * @param  string  $comparison
     * @param  int  $arity
     * @return void
     */
    #[DataProvider('ruleProvider')]
    public function testRuleNamesHowItGovernsItsField(string $rule, string $effect, string $branch, string $comparison, int $arity): void
    {
        self::assertSame(['effect' => $effect, 'branch' => $branch, 'comparison' => $comparison, 'arity' => $arity], ValuePresenceRules::of($rule));
    }

    /**
     * Test that any other rule has no definition.
     *
     * @return void
     */
    public function testOtherRuleHasNoDefinition(): void
    {
        self::assertNull(ValuePresenceRules::of('required_with'));
        self::assertNull(ValuePresenceRules::of('accepted_if'));
    }
}
