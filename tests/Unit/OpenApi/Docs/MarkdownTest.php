<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Docs\Markdown;

/**
 * Tests for the Markdown formatting of generated guide values.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Markdown::class)]
final class MarkdownTest extends TestCase
{
    /**
     * Test that a cell escapes each pipe and turns each line ending into one
     * space.
     *
     * @return void
     */
    public function testCellEscapesPipesAndLineBreaks(): void
    {
        self::assertSame('a\|b c d e', Markdown::cell("a|b\r\nc\nd\re"));
    }

    /**
     * Provide values with the code span each renders as.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function codeProvider(): iterable
    {
        yield 'plain' => ['platform', '`platform`'];
        yield 'backtick' => ['a`b', '``a`b``'];
        yield 'double backtick' => ['a``b', '`a``b`'];
        yield 'single and double backticks' => ['a``b`c', '```a``b`c```'];
        yield 'only backticks' => ['``', '` `` `'];
        yield 'leading backtick' => ['`a', '`` `a ``'];
        yield 'trailing backtick' => ['a`', '`` a` ``'];
        yield 'edge spaces' => [' a ', '`  a  `'];
        yield 'leading space' => [' a', '` a`'];
        yield 'trailing space' => ['a ', '`a `'];
        yield 'one space' => [' ', '` `'];
        yield 'two spaces' => ['  ', '`  `'];
        yield 'spaces around a tab' => [" \t ", "`  \t  `"];
        yield 'line break' => ["a\nb", '`a b`'];
        yield 'edge line endings' => ["\na\r\n", '`  a  `'];
        yield 'pipe' => ['a|b', '`a|b`'];
    }

    /**
     * Test that a value is wrapped in the shortest fence it does not contain,
     * padded only where an edge backtick or space would otherwise be lost.
     *
     * @param  string  $value
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('codeProvider')]
    public function testCodeWrapsAValue(string $value, string $expected): void
    {
        self::assertSame($expected, Markdown::code($value));
    }

    /**
     * Provide values with the table cell each renders as.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function codeCellProvider(): iterable
    {
        yield 'pipe' => ['a|b', '`a\|b`'];
        yield 'backticked pipe' => ['`|`', '`` `\|` ``'];
        yield 'escaped pipe' => ['a\|b', '`a\\\|b`'];
    }

    /**
     * Test that a code cell escapes each pipe inside the span.
     *
     * @param  string  $value
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('codeCellProvider')]
    public function testCodeCellEscapesPipesInsideTheSpan(string $value, string $expected): void
    {
        self::assertSame($expected, Markdown::codeCell($value));
    }

    /**
     * Test that an empty value reads as a plain marker, since no code span can
     * hold it.
     *
     * @return void
     */
    public function testEmptyValueReadsAsAMarker(): void
    {
        self::assertSame('(empty string)', Markdown::code(''));
        self::assertSame('(empty string)', Markdown::codeCell(''));
    }

    /**
     * Provide every non-empty value the formatter is exercised with.
     *
     * @return iterable<string, array{string}>
     */
    public static function valueProvider(): iterable
    {
        foreach ([...self::codeProvider(), ...self::codeCellProvider()] as $name => [$value]) {
            yield $name => [$value];
        }
    }

    /**
     * Test that a code cell renders as exactly the value in a table.
     *
     * @param  string  $value
     * @return void
     *
     * @throws \League\CommonMark\Exception\CommonMarkException
     */
    #[DataProvider('valueProvider')]
    public function testCodeCellRendersIntactInATable(string $value): void
    {
        $html = $this->render("| Value |\n| --- |\n| " . Markdown::codeCell($value) . " |\n");

        self::assertSame(1, preg_match('#<td>(.*)</td>#s', $html, $cell));
        self::assertSame($this->expectedHtml($value), $cell[1]);
    }

    /**
     * Test that a code span renders as exactly the value in prose.
     *
     * @param  string  $value
     * @return void
     *
     * @throws \League\CommonMark\Exception\CommonMarkException
     */
    #[DataProvider('valueProvider')]
    public function testCodeRendersIntactInProse(string $value): void
    {
        $html = $this->render('Value ' . Markdown::code($value) . ".\n");

        self::assertSame('<p>Value ' . $this->expectedHtml($value) . ".</p>\n", $html);
    }

    /**
     * Render the Markdown as GitHub Flavored Markdown.
     *
     * @param  string  $markdown
     * @return string
     *
     * @throws \League\CommonMark\Exception\CommonMarkException
     */
    private function render(string $markdown): string
    {
        return (new GithubFlavoredMarkdownConverter)->convert($markdown)->getContent();
    }

    /**
     * Build the HTML a value renders as once its line endings become spaces.
     *
     * @param  string  $value
     * @return string
     */
    private function expectedHtml(string $value): string
    {
        return '<code>' . htmlspecialchars(str_replace(["\r\n", "\n", "\r"], ' ', $value), ENT_COMPAT) . '</code>';
    }
}
