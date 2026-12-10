<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\Description;

/**
 * Tests for the Description attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Description::class)]
final class DescriptionTest extends TestCase
{
    /**
     * Test that the attribute carries the description it was given.
     *
     * @return void
     */
    public function testCarriesTheDescription(): void
    {
        self::assertSame('How a user proves they own an account.', (new Description('How a user proves they own an account.'))->description);
    }

    /**
     * Provide the blank descriptions.
     *
     * @return iterable<string, array{string}>
     */
    public static function blankDescriptions(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \t\n"];
    }

    /**
     * Test that a blank description is refused.
     *
     * @param  string  $description
     * @return void
     */
    #[DataProvider('blankDescriptions')]
    public function testRefusesABlankDescription(string $description): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^A description must not be blank$/');

        new Description($description);
    }
}
