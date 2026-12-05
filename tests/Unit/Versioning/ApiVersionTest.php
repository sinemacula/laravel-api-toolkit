<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\ApiVersionRegistry;
use SineMacula\ApiToolkit\Versioning\Enums\ApiVersionStatus;
use Tests\TestCase;

/**
 * Tests for a published API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApiVersion::class)]
final class ApiVersionTest extends TestCase
{
    /**
     * Test that the gates compare the version against a published date.
     *
     * @return void
     */
    public function testGatesCompareAgainstAPublishedDate(): void
    {
        $registry = $this->registry();
        $version  = $registry->get('2027-03-01');

        self::assertSame([false, true], [$version->isBefore('2026-01-01'), $version->isAtLeast('2026-01-01')]);
        self::assertSame([false, true], [$version->isBefore('2027-03-01'), $version->isAtLeast('2027-03-01')]);
        self::assertSame([true, false], [$version->isBefore('2028-01-01'), $version->isAtLeast('2028-01-01')]);
    }

    /**
     * Test that a gate on a date no version is published under fails, so a
     * mistyped date is caught.
     *
     * @return void
     */
    public function testGateOnAnUnpublishedDateFails(): void
    {
        $version = $this->registry()->get('2027-03-01');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No API version is published as [2027-03-02].');

        $version->isAtLeast('2027-03-02');
    }

    /**
     * Test that the isBefore gate fails on an unpublished date too.
     *
     * @return void
     */
    public function testIsBeforeGateOnAnUnpublishedDateFails(): void
    {
        $version = $this->registry()->get('2027-03-01');

        $this->expectException(\InvalidArgumentException::class);

        $version->isBefore('2027-02-30');
    }

    /**
     * Test that a version is staged until its date arrives in UTC.
     *
     * @return void
     */
    public function testVersionIsStagedUntilItsDateArrivesInUtc(): void
    {
        $version = $this->registry()->get('2027-03-01');

        Carbon::setTestNow(Carbon::parse('2027-02-28 23:59:59', 'UTC'));

        self::assertTrue($version->isStaged());
        self::assertFalse($version->isSelectable());

        Carbon::setTestNow(Carbon::parse('2027-03-01 00:00:00', 'UTC'));

        self::assertFalse($version->isStaged());
        self::assertTrue($version->isSelectable());

        Carbon::setTestNow(Carbon::parse('2027-02-28 20:00:00', 'America/New_York'));

        self::assertFalse($version->isStaged());
    }

    /**
     * Test that a retired version cannot be selected.
     *
     * @return void
     */
    public function testRetiredVersionIsNotSelectable(): void
    {
        Carbon::setTestNow(Carbon::parse('2028-01-01', 'UTC'));

        self::assertFalse($this->registry()->get('2026-01-01')->isSelectable());
        self::assertTrue($this->registry()->get('2027-03-01')->isSelectable());
    }

    /**
     * Test that a version's status follows its lifecycle in UTC, retirement
     * taking precedence over staging and staging over deprecation.
     *
     * @return void
     */
    public function testStatusFollowsTheLifecycle(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01', 'deprecated_at' => '2026-06-01', 'retired' => true],
            ['date' => '2026-03-01', 'deprecated_at' => '2027-01-01'],
            ['date' => '2026-06-01'],
            ['date' => '2027-03-01', 'deprecated_at' => '2026-01-01'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-31 23:59:59', 'UTC'));

        $statuses = static fn (): array => array_map(static fn (ApiVersion $version): ApiVersionStatus => $version->status(), $registry->all());

        self::assertSame([ApiVersionStatus::RETIRED, ApiVersionStatus::SUPPORTED, ApiVersionStatus::SUPPORTED, ApiVersionStatus::STAGED], $statuses());

        Carbon::setTestNow(Carbon::parse('2027-01-01 00:00:00', 'UTC'));

        self::assertSame([ApiVersionStatus::RETIRED, ApiVersionStatus::DEPRECATED, ApiVersionStatus::SUPPORTED, ApiVersionStatus::STAGED], $statuses());

        Carbon::setTestNow(Carbon::parse('2027-03-01 00:00:00', 'UTC'));

        self::assertSame(ApiVersionStatus::DEPRECATED, $registry->get('2027-03-01')->status());
    }

    /**
     * Test that the static accessors read the version in effect.
     *
     * @return void
     */
    public function testStaticAccessorsReadTheVersionInEffect(): void
    {
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-03-01']]);

        $outside = ApiVersion::find();
        $date    = ApiVersion::using('2026-01-01', static fn (): string => ApiVersion::current()->date);

        self::assertNull($outside);
        self::assertSame('2026-01-01', $date);

        $request = Request::create('/');
        $request->attributes->set(ApiVersion::class, $this->registry()->get('2027-03-01'));

        $this->app?->instance('request', $request);

        self::assertSame('2027-03-01', ApiVersion::find()?->date);
    }

    /**
     * Build a registry of an oldest, retired version and a newer one.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry
     */
    private function registry(): ApiVersionRegistry
    {
        return ApiVersionRegistry::from([
            ['date' => '2026-01-01', 'retired' => true],
            ['date' => '2027-03-01'],
            ['date' => '2028-01-01'],
        ]);
    }
}
