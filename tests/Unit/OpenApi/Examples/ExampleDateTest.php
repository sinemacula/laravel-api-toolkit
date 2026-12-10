<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\DateFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDate;

/**
 * Tests for the date every date example is rendered from.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleDate::class)]
final class ExampleDateTest extends TestCase
{
    /** @var string The default timezone before the test */
    private string $timezone;

    /**
     * Pin the default timezone to UTC.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->timezone = date_default_timezone_get();

        date_default_timezone_set('UTC');
    }

    /**
     * Restore the default timezone, date handler and serializer.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        DateFactory::useDefault();
        (new DateFactory)->serializeUsing(null);

        parent::tearDown();
    }

    /**
     * Test that the example date is midnight on 1 January 2025 in the default
     * timezone, encoded as a JSON response encodes a date.
     *
     * @param  string  $timezone
     * @param  string  $json
     * @return void
     */
    #[TestWith(['UTC', '2025-01-01T00:00:00.000000Z'])]
    #[TestWith(['Europe/Paris', '2024-12-31T23:00:00.000000Z'])]
    public function testEncodesLocalMidnightAsAResponseDoes(string $timezone, string $json): void
    {
        date_default_timezone_set($timezone);

        self::assertSame('2025-01-01 00:00:00 ' . $timezone, ExampleDate::date()->format('Y-m-d H:i:s e'));
        self::assertSame($json, ExampleDate::json());
        self::assertSame(json_encode($json), json_encode(ExampleDate::date()));
    }

    /**
     * Test that a global serializer emitting an RFC 3339 date-time encodes the
     * example date.
     *
     * @return void
     */
    public function testEncodesThroughAGlobalSerializer(): void
    {
        date_default_timezone_set('Europe/Paris');
        (new DateFactory)->serializeUsing(static fn (CarbonInterface $date): string => $date->format(DATE_ATOM));

        self::assertSame('2025-01-01T00:00:00+01:00', ExampleDate::json());
    }

    /**
     * Test that a serializer emitting anything but an RFC 3339 date-time leaves
     * the example date in ISO 8601.
     *
     * @param  mixed  $encoded
     * @return void
     */
    #[TestWith(['2025-01-01 00:00:00'])]
    #[TestWith([1735689600])]
    public function testFallsBackToIso8601ForAnotherEncoding(mixed $encoded): void
    {
        (new DateFactory)->serializeUsing(static fn (): mixed => $encoded);

        self::assertSame('2025-01-01T00:00:00+00:00', ExampleDate::json());
    }

    /**
     * Test that the example date is created by the configured date class.
     *
     * @return void
     */
    public function testCreatesTheConfiguredDateClass(): void
    {
        DateFactory::use(CarbonImmutable::class);

        self::assertInstanceOf(CarbonImmutable::class, ExampleDate::date());
    }

    /**
     * Test that the example date passes through a configured date handler,
     * whose own encoding the JSON form follows.
     *
     * @return void
     */
    public function testPassesThroughTheConfiguredDateHandler(): void
    {
        DateFactory::useCallable(static fn (Carbon $date): CarbonInterface => $date->settings(['toJsonFormat' => DATE_ATOM])->setTimezone('Asia/Tokyo'));

        self::assertSame('2025-01-01T09:00:00+09:00', ExampleDate::json());
    }
}
