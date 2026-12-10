<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Examples\DeclaredExample;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;
use Tests\TestCase;

/**
 * Tests for an example read from a declared example file.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DeclaredExample::class)]
final class DeclaredExampleTest extends TestCase
{
    /** The path the failure messages name */
    private const string PATH = '/docs/examples/auth/sign-in.example.json';

    /**
     * Test that the Example Object gives the summary and description only when
     * set, in specification order, and always the value.
     *
     * @return void
     */
    public function testExampleObjectGivesItsTextOnlyWhenSet(): void
    {
        self::assertSame(['value' => ['token' => 't']], (new DeclaredExample(['token' => 't']))->toArray());
        self::assertSame(['value' => null], (new DeclaredExample(null))->toArray());
        self::assertSame(['summary' => 'Signed in', 'value' => 1], (new DeclaredExample(1, 'Signed in'))->toArray());
        self::assertSame(['description' => 'By passkey.', 'value' => 1], (new DeclaredExample(1, description: 'By passkey.'))->toArray());
        self::assertSame(
            ['summary' => 'Signed in', 'description' => 'By passkey.', 'value' => 1],
            (new DeclaredExample(1, 'Signed in', 'By passkey.'))->toArray(),
        );
    }

    /**
     * Provide an Example Object file and the Example Object it is read as.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function exampleObjectProvider(): iterable
    {
        yield 'summary and value' => ['{"value": {"token": "t"}, "summary": "Signed in"}', '{"summary":"Signed in","value":{"token":"t"}}'];
        yield 'with a description' => ['{"summary": "Signed in", "description": "By passkey.", "value": 1}', '{"summary":"Signed in","description":"By passkey.","value":1}'];
        yield 'empty text' => ['{"summary": "", "description": "", "value": 1}', '{"summary":"","description":"","value":1}'];
        yield 'a null value' => ['{"summary": "Nothing", "value": null}', '{"summary":"Nothing","value":null}'];
        yield 'an empty object and list' => ['{"summary": "Empty", "value": {"meta": {}, "data": []}}', '{"summary":"Empty","value":{"meta":{},"data":[]}}'];
    }

    /**
     * Test that an Example Object file is read as its summary, description and
     * value, the value decoded as written.
     *
     * @param  string  $file
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('exampleObjectProvider')]
    public function testReadsAnExampleObjectFile(string $file, string $expected): void
    {
        $example = DeclaredExample::fromExampleObject(json_decode($file, flags: JSON_THROW_ON_ERROR), self::PATH);

        self::assertSame($expected, json_encode($example->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Provide a file that is not an Example Object and the reason it fails.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function malformedProvider(): iterable
    {
        $shape   = 'must hold an Example Object: a JSON object with a summary and a value.';
        $unknown = 'holds the unknown key [%s]; an Example Object takes only summary, description and value.';

        yield 'a list' => ['[{"summary": "Signed in", "value": 1}]', $shape];
        yield 'a string' => ['"Signed in"', $shape];
        yield 'null' => ['null', $shape];
        yield 'no summary' => ['{"description": "By passkey.", "value": 1}', $shape];
        yield 'no value' => ['{"summary": "Signed in"}', $shape];
        yield 'an external value' => ['{"summary": "Signed in", "value": 1, "externalValue": "https://example.com"}', sprintf($unknown, 'externalValue')];
        yield 'an extension' => ['{"summary": "Signed in", "x-note": "n", "value": 1}', sprintf($unknown, 'x-note')];
        yield 'a key in another case' => ['{"summary": "Signed in", "Summary": "s", "value": 1}', sprintf($unknown, 'Summary')];
        yield 'a numeric summary' => ['{"summary": 1, "value": 1}', 'must give its summary as a string.'];
        yield 'a null summary' => ['{"summary": null, "value": 1}', 'must give its summary as a string.'];
        yield 'a numeric description' => ['{"summary": "Signed in", "description": 1, "value": 1}', 'must give its description as a string.'];
        yield 'a null description' => ['{"summary": "Signed in", "description": null, "value": 1}', 'must give its description as a string.'];
    }

    /**
     * Test that a file that is not an Example Object fails, naming the file and
     * the reason.
     *
     * @param  string  $file
     * @param  string  $reason
     * @return void
     */
    #[DataProvider('malformedProvider')]
    public function testFileThatIsNotAnExampleObjectFails(string $file, string $reason): void
    {
        $this->expectException(ExampleDeclarationException::class);
        $this->expectExceptionMessage('The example file [' . self::PATH . '] ' . $reason);

        DeclaredExample::fromExampleObject(json_decode($file, flags: JSON_THROW_ON_ERROR), self::PATH);
    }
}
