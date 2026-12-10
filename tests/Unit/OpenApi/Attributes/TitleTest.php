<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\Title;

/**
 * Tests for the Title attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Title::class)]
final class TitleTest extends TestCase
{
    /**
     * Test that the attribute carries the title it was given.
     *
     * @return void
     */
    public function testCarriesTheTitle(): void
    {
        self::assertSame('Verification method', (new Title('Verification method'))->title);
    }

    /**
     * Provide the blank titles.
     *
     * @return iterable<string, array{string}>
     */
    public static function blankTitles(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \t\n"];
    }

    /**
     * Test that a blank title is refused.
     *
     * @param  string  $title
     * @return void
     */
    #[DataProvider('blankTitles')]
    public function testRefusesABlankTitle(string $title): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^A title must not be blank$/');

        new Title($title);
    }
}
