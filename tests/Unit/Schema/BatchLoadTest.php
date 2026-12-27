<?php

declare(strict_types = 1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Schema\BatchLoad;

/**
 * Tests for how a batched field loads.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(BatchLoad::class)]
final class BatchLoadTest extends TestCase
{
    /**
     * Test that a load is an unbounded single value, empty as null, by default.
     *
     * @return void
     */
    public function testDefaultsToAnUnboundedNullableValue(): void
    {
        $load = new BatchLoad(static fn (): array => []);

        self::assertSame([false, null, null], [$load->list, $load->size, $load->empty]);
    }
}
