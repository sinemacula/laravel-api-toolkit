<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\ExampleDeclaration;

/**
 * Tests for the rules every example directive's name and file follow.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleDeclaration::class)]
final class ExampleDeclarationTest extends TestCase
{
    /** The kind of example the failure messages name */
    private const string KIND = 'A request example';

    /**
     * Test that a name that stays a map key and a relative path to a visible
     * .json file are accepted.
     *
     * @return void
     */
    public function testAcceptsAMapKeyNameAndARelativeJsonFile(): void
    {
        $this->expectNotToPerformAssertions();

        ExampleDeclaration::assertName(self::KIND, 'password');
        ExampleDeclaration::assertName(self::KIND, '01');
        ExampleDeclaration::assertName(self::KIND, '1.0');
        ExampleDeclaration::assertFile(self::KIND, 'auth/sign-in/password.json');
    }

    /**
     * Test that an empty name is refused.
     *
     * @return void
     */
    public function testRefusesAnEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A request example must have a name');

        ExampleDeclaration::assertName(self::KIND, '');
    }

    /**
     * Test that an integer name, which would export the examples as a list, is
     * refused.
     *
     * @return void
     */
    public function testRefusesAnIntegerName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A request example name must not be an integer, [0] given');

        ExampleDeclaration::assertName(self::KIND, '0');
    }

    /**
     * Provide files that are not a relative path to a visible .json file.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidFiles(): iterable
    {
        yield 'absolute' => ['/auth/signed-in.json'];
        yield 'backslash' => ['auth\signed-in.json'];
        yield 'current directory segment' => ['./signed-in.json'];
        yield 'parent directory segment' => ['auth/../signed-in.json'];
        yield 'empty segment' => ['auth//signed-in.json'];
        yield 'hidden file' => ['auth/.signed-in.json'];
        yield 'hidden directory' => ['.drafts/signed-in.json'];
        yield 'not json' => ['auth/signed-in.yaml'];
        yield 'json not last' => ['auth/signed-in.json.bak'];
        yield 'empty' => [''];
    }

    /**
     * Test that a file that is not a relative path to a visible .json file
     * inside the examples directory is refused.
     *
     * @param  string  $file
     * @return void
     */
    #[DataProvider('invalidFiles')]
    public function testRefusesAFileOutsideTheExamplesDirectory(string $file): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A request example file must be a relative path to a visible .json file inside the examples directory, [%s] given', $file));

        ExampleDeclaration::assertFile(self::KIND, $file);
    }
}
