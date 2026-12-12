<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\OpenApi\PathResponseStatusController;

/**
 * Tests for the ResponseStatus attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResponseStatus::class)]
final class ResponseStatusTest extends TestCase
{
    /**
     * Provide every success status with whether it answers with no body.
     *
     * @return iterable<string, array{\SineMacula\Http\Enums\HttpStatus, bool}>
     */
    public static function successStatuses(): iterable
    {
        foreach (HttpStatus::cases() as $status) {

            if (!$status->isSuccess()) {
                continue;
            }

            yield $status->name => [$status, in_array($status, [HttpStatus::NO_CONTENT, HttpStatus::RESET_CONTENT], true)];
        }
    }

    /**
     * Test that a success status is carried, bodyless only for 204 or 205.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @param  bool  $noContent
     * @return void
     */
    #[DataProvider('successStatuses')]
    public function testCarriesASuccessStatus(HttpStatus $status, bool $noContent): void
    {
        $directive = new ResponseStatus($status);

        self::assertSame($status, $directive->status);
        self::assertSame($noContent, $directive->hasNoContent());
    }

    /**
     * Provide statuses outside the success range.
     *
     * @return iterable<string, array{\SineMacula\Http\Enums\HttpStatus}>
     */
    public static function nonSuccessStatuses(): iterable
    {
        yield 'informational' => [HttpStatus::EARLY_HINTS];
        yield 'redirection' => [HttpStatus::MULTIPLE_CHOICES];
        yield 'not modified' => [HttpStatus::NOT_MODIFIED];
        yield 'client error' => [HttpStatus::NOT_FOUND];
        yield 'server error' => [HttpStatus::INTERNAL_SERVER_ERROR];
    }

    /**
     * Test that a status outside the success range is refused.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @return void
     */
    #[DataProvider('nonSuccessStatuses')]
    public function testRefusesAStatusOutsideTheSuccessRange(HttpStatus $status): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A response status must be a success status, [%d] given', $status->value));

        new ResponseStatus($status);
    }

    /**
     * Test that the description is absent unless one is given, then kept as
     * given.
     *
     * @return void
     */
    public function testCarriesAnOptionalDescription(): void
    {
        self::assertNull((new ResponseStatus(HttpStatus::ACCEPTED))->description);
        self::assertSame(' The export was queued. ', (new ResponseStatus(HttpStatus::ACCEPTED, ' The export was queued. '))->description);
    }

    /**
     * Provide descriptions holding nothing but whitespace.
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
        $this->expectExceptionMessageMatches('/^A response description must not be blank$/');

        new ResponseStatus(HttpStatus::ACCEPTED, $description);
    }

    /**
     * Test that the directive is read back off a method declaration.
     *
     * @return void
     */
    public function testIsReadBackFromAMethodDeclaration(): void
    {
        $queue  = (new \ReflectionMethod(PathResponseStatusController::class, 'queue'))->getAttributes(ResponseStatus::class);
        $export = (new \ReflectionMethod(PathResponseStatusController::class, 'export'))->getAttributes(ResponseStatus::class);

        self::assertCount(1, $queue);
        self::assertSame(HttpStatus::ACCEPTED, $queue[0]->newInstance()->status);
        self::assertNull($queue[0]->newInstance()->description);
        self::assertCount(1, $export);
        self::assertSame('The export was queued.', $export[0]->newInstance()->description);
    }
}
