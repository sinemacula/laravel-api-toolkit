<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Enums\ChangeKind;

/**
 * Tests for the ChangeKind enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ChangeKind::class)]
final class ChangeKindTest extends TestCase
{
    /**
     * Test that each kind is backed by the value a change note carries.
     *
     * @return void
     */
    public function testCasesAreBackedByTheirNoteValues(): void
    {
        $cases = array_map(static fn (ChangeKind $case): array => [$case->name, $case->value], ChangeKind::cases());

        self::assertSame([
            ['NEW', 'new'],
            ['CHANGED', 'changed'],
            ['FIXED', 'fixed'],
            ['BREAKING', 'breaking'],
            ['DEPRECATED', 'deprecated'],
        ], $cases);
    }
}
