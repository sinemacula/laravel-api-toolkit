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
     * Test that the status, code and file are carried, for a client and a
     * server error alike.
     *
     * @return void
     */
    public function testCarriesItsStatusCodeAndFile(): void
    {
        $invalid = new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'auth/sign-in/invalid.json');
        $failed  = new ErrorExample(HttpStatus::INTERNAL_SERVER_ERROR, ErrorCode::UNHANDLED_ERROR, 'failed.json');

        self::assertSame(HttpStatus::UNPROCESSABLE_CONTENT, $invalid->status);
        self::assertSame(ErrorCode::INVALID_INPUT, $invalid->code);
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

        new ErrorExample($status, ErrorCode::INVALID_INPUT, 'invalid.json');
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

        new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'invalid.yaml');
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
