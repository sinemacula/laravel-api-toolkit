<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Attributes\ErrorExample;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;

/**
 * Tests for the ErrorExample attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ErrorExample::class)]
final class ErrorExampleTest extends TestCase
{
    /**
     * Test that the status, code, name and file are carried, for a client and a
     * server error alike.
     *
     * @return void
     */
    public function testCarriesItsStatusCodeNameAndFile(): void
    {
        $invalid = new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'wrong-password', 'auth/sign-in/invalid.json');
        $failed  = new ErrorExample(HttpStatus::INTERNAL_SERVER_ERROR, ErrorCode::UNHANDLED_ERROR, 'failed', 'failed.json');

        self::assertSame(HttpStatus::UNPROCESSABLE_CONTENT, $invalid->status);
        self::assertSame(ErrorCode::INVALID_INPUT, $invalid->code);
        self::assertSame('wrong-password', $invalid->name);
        self::assertSame('auth/sign-in/invalid.json', $invalid->file);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $failed->status);
    }

    /**
     * Provide statuses outside the error range.
     *
     * @return iterable<string, array{\SineMacula\Http\Enums\HttpStatus}>
     */
    public static function nonErrorStatuses(): iterable
    {
        yield 'informational' => [HttpStatus::EARLY_HINTS];
        yield 'success' => [HttpStatus::OK];
        yield 'redirection' => [HttpStatus::MULTIPLE_CHOICES];
    }

    /**
     * Test that a status outside the error range is refused.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @return void
     */
    #[DataProvider('nonErrorStatuses')]
    public function testRefusesAStatusOutsideTheErrorRange(HttpStatus $status): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('An error example must name an error status, [%d] given', $status->value));

        new ErrorExample($status, ErrorCode::INVALID_INPUT, 'invalid', 'invalid.json');
    }

    /**
     * Provide a name that cannot key an examples map.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function unusableNames(): iterable
    {
        yield 'empty' => ['', 'An error example must have a name'];
        yield 'an integer' => ['42', 'An error example name must not be an integer, [42] given'];
    }

    /**
     * Test that a name that cannot key an examples map is refused.
     *
     * @param  string  $name
     * @param  string  $message
     * @return void
     */
    #[DataProvider('unusableNames')]
    public function testRefusesANameThatCannotKeyAnExamplesMap(string $name, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, $name, 'invalid.json');
    }

    /**
     * Provide a name of the form the generated error examples take.
     *
     * @return iterable<string, array{string}>
     */
    public static function generatedNames(): iterable
    {
        yield 'a code' => ['Error10106'];
        yield 'a single digit' => ['Error1'];
        yield 'a negative code' => ['Error-1'];
    }

    /**
     * Test that a name of the form a generated error example takes is refused.
     *
     * @param  string  $name
     * @return void
     */
    #[DataProvider('generatedNames')]
    public function testRefusesTheNameOfAGeneratedExample(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('An error example name must not take the form Error<code> of the generated examples, [%s] given', $name));

        new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, $name, 'invalid.json');
    }

    /**
     * Test that a name merely resembling a generated example's is accepted.
     *
     * @return void
     */
    public function testAcceptsANameResemblingAGeneratedExamples(): void
    {
        foreach ([\Error::class, 'ErrorFoo', 'error10106', 'Error10106a', 'MyError10106'] as $name) {
            self::assertSame($name, (new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, $name, 'invalid.json'))->name);
        }
    }

    /**
     * Test that a file outside the examples directory is refused.
     *
     * @return void
     */
    public function testRefusesAFileOutsideTheExamplesDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An error example file must be a relative path to a visible .json file inside the examples directory, [invalid.yaml] given');

        new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'invalid', 'invalid.yaml');
    }

    /**
     * Test that the directive repeats on a method.
     *
     * @return void
     */
    public function testRepeatsOnAMethod(): void
    {
        $attributes = (new \ReflectionMethod(PathDeclaredExampleController::class, 'duplicatedError'))->getAttributes(ErrorExample::class);
        $target     = (new \ReflectionClass(ErrorExample::class))->getAttributes(\Attribute::class)[0]->newInstance();
        $files      = array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->file, $attributes);

        self::assertSame(['auth/sign-in-422.json', 'auth/sign-up-422.json'], $files);
        self::assertSame(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE, $target->flags);
    }
}
