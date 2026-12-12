<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Fixtures\Enums\TicketPriority;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\OpenApi\WidgetShape;

/**
 * Tests for the reference to a class from a DefinesSchema schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(SchemaReference::class)]
final class SchemaReferenceTest extends TestCase
{
    /**
     * Test that a reference keeps the class it names and is not narrowed.
     *
     * @return void
     */
    public function testReferenceKeepsItsClassUnnarrowed(): void
    {
        $reference = SchemaReference::to(UserStatus::class);

        self::assertSame(UserStatus::class, $reference->class);
        self::assertNull($reference->cases());
        self::assertSame(WidgetShape::class, SchemaReference::to(WidgetShape::class)->class);
    }

    /**
     * Test that a reference naming no class is refused.
     *
     * @return void
     */
    public function testReferenceNamingNoClassIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A schema reference must name a class or an enum, "App\Missing" given');

        SchemaReference::to('App\Missing');
    }

    /**
     * Test that only() accepts the given cases, whether listed, collected or
     * given alone, a later call replacing them.
     *
     * @return void
     */
    public function testOnlyAcceptsTheGivenCases(): void
    {
        $reference = SchemaReference::to(UserStatus::class);

        self::assertSame([UserStatus::ACTIVE, UserStatus::BANNED], $reference->only([UserStatus::BANNED, UserStatus::ACTIVE])->cases());
        self::assertSame([UserStatus::INACTIVE], $reference->only(collect([UserStatus::INACTIVE]))->cases());
        self::assertSame([UserStatus::BANNED], $reference->only(UserStatus::BANNED)->cases());
        self::assertSame([UserStatus::BANNED], $reference->only(UserStatus::ACTIVE)->only(UserStatus::BANNED)->cases());
    }

    /**
     * Test that except() accepts every case but the given ones, whether listed,
     * collected or given alone, a later call replacing them.
     *
     * @return void
     */
    public function testExceptAcceptsEveryCaseButTheGivenOnes(): void
    {
        $reference = SchemaReference::to(UserStatus::class);

        self::assertSame([UserStatus::INACTIVE], $reference->except([UserStatus::BANNED, UserStatus::ACTIVE])->cases());
        self::assertSame([UserStatus::ACTIVE, UserStatus::BANNED], $reference->except(collect([UserStatus::INACTIVE]))->cases());
        self::assertSame([UserStatus::ACTIVE, UserStatus::INACTIVE], $reference->except(UserStatus::BANNED)->cases());
        self::assertSame([], $reference->except(UserStatus::cases())->cases());
        self::assertSame([UserStatus::ACTIVE, UserStatus::INACTIVE], $reference->except(UserStatus::ACTIVE)->except(UserStatus::BANNED)->cases());
    }

    /**
     * Test that only() wins over except() whichever is called first.
     *
     * @return void
     */
    public function testOnlyWinsOverExcept(): void
    {
        $reference = SchemaReference::to(UserStatus::class);

        self::assertSame([UserStatus::ACTIVE], $reference->only(UserStatus::ACTIVE)->except(UserStatus::ACTIVE)->cases());
        self::assertSame([UserStatus::ACTIVE], $reference->except(UserStatus::ACTIVE)->only(UserStatus::ACTIVE)->cases());
    }

    /**
     * Test that an empty list restricts nothing.
     *
     * @return void
     */
    public function testEmptyListRestrictsNothing(): void
    {
        $reference = SchemaReference::to(UserStatus::class);

        self::assertSame([UserStatus::ACTIVE, UserStatus::INACTIVE], $reference->only([])->except(UserStatus::BANNED)->cases());
        self::assertSame([UserStatus::ACTIVE, UserStatus::INACTIVE], $reference->except(UserStatus::BANNED)->only([])->cases());
        self::assertNull($reference->only([])->except([])->cases());
    }

    /**
     * Test that a case listed twice is accepted once.
     *
     * @return void
     */
    public function testCaseListedTwiceIsAcceptedOnce(): void
    {
        self::assertSame([UserStatus::ACTIVE], SchemaReference::to(UserStatus::class)->only([UserStatus::ACTIVE, UserStatus::ACTIVE])->cases());
    }

    /**
     * Test that narrowing returns a copy and leaves the reference unnarrowed.
     *
     * @return void
     */
    public function testNarrowingLeavesTheReferenceUnnarrowed(): void
    {
        $reference = SchemaReference::to(UserStatus::class);
        $narrowed  = $reference->only(UserStatus::ACTIVE);

        $narrowed->except(UserStatus::BANNED);
        $reference->except(UserStatus::BANNED);

        self::assertNull($reference->cases());
        self::assertSame(UserStatus::class, $narrowed->class);
        self::assertSame([UserStatus::ACTIVE], $narrowed->cases());
    }

    /**
     * Test that narrowing a reference to a class that is not an enum is
     * refused.
     *
     * @return void
     */
    public function testNarrowingAClassThatIsNotAnEnumIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Only an enum reference is narrowed to cases, [%s] is not an enum', WidgetShape::class));

        SchemaReference::to(WidgetShape::class)->except([]);
    }

    /**
     * Provide values that are not a case of the referenced enum, each with how
     * the refusal names it.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function foreignCases(): iterable
    {
        yield 'another enum\'s case' => [TicketPriority::HIGH, TicketPriority::class . '::HIGH'];
        yield 'a backing value' => ['active', 'string'];
    }

    /**
     * Test that narrowing to a value that is not a case of the enum is refused.
     *
     * @param  mixed  $value
     * @param  string  $given
     * @return void
     */
    #[DataProvider('foreignCases')]
    public function testNarrowingToAValueNotACaseIsRefused(mixed $value, string $given): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Only a case of [%s] narrows its reference, [%s] given', UserStatus::class, $given));

        SchemaReference::to(UserStatus::class)->only([UserStatus::ACTIVE, $value]); // @phpstan-ignore argument.type
    }
}
