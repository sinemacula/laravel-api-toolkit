<?php

declare(strict_types = 1);

namespace Tests\Unit\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Enums\OperationOrder;

/**
 * Tests for the OperationOrder enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(OperationOrder::class)]
final class OperationOrderTest extends TestCase
{
    /**
     * Test that each case is backed by the value the config file names.
     *
     * @return void
     */
    public function testCasesAreBackedByTheirConfigValues(): void
    {
        $cases = array_map(static fn (OperationOrder $case): array => [$case->name, $case->value], OperationOrder::cases());

        self::assertSame([['REGISTRATION', 'registration'], ['RESOURCE', 'resource']], $cases);
    }
}
