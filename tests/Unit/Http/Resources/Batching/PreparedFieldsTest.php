<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources\Batching;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Http\Resources\Batching\PreparedFields;

/**
 * Tests for the values a resource settles before rendering.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PreparedFields::class)]
final class PreparedFieldsTest extends TestCase
{
    /**
     * Test that a held value is returned with whether it was cut, and that an
     * unknown field is told apart from a null value.
     *
     * @return void
     */
    public function testHoldsEachValueUntilTheRender(): void
    {
        $prepared = new PreparedFields;

        $prepared->hold('presence', null);
        $prepared->hold('posts', ['a'], true);

        self::assertSame([null, false], $prepared->get('presence'));
        self::assertSame([['a'], true], $prepared->get('posts'));
        self::assertNull($prepared->get('name'));
    }
}
