<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\CurrentApiVersion;
use Tests\TestCase;

/**
 * Tests for the tracker of the API version in effect.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(CurrentApiVersion::class)]
final class CurrentApiVersionTest extends TestCase
{
    /**
     * Set up a registry of a retired, a released and a staged version.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-06-01', 'UTC'));

        Config::set('api-toolkit.versioning.versions', [
            ['date' => '2026-01-01', 'retired' => true],
            ['date' => '2027-03-01'],
            ['date' => '2028-01-01'],
        ]);
    }

    /**
     * Test that outside a versioned context there is no version, and getting
     * one fails rather than guessing.
     *
     * @return void
     */
    public function testNoVersionIsInEffectOutsideAVersionedContext(): void
    {
        $current = new CurrentApiVersion;

        self::assertNull($current->find());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No API version is in effect; set one with ApiVersion::using().');

        $current->get();
    }

    /**
     * Test that the version negotiated for the bound request is in effect.
     *
     * @return void
     */
    public function testNegotiatedVersionOfTheBoundRequestIsInEffect(): void
    {
        $this->bindRequestUnder('2027-03-01');

        self::assertSame('2027-03-01', (new CurrentApiVersion)->get()->date);
    }

    /**
     * Test that each request's version is read from that request, so one
     * request's version never carries into the next.
     *
     * @return void
     */
    public function testVersionIsReadFromEachRequest(): void
    {
        $current = new CurrentApiVersion;

        $this->bindRequestUnder('2027-03-01');

        self::assertSame('2027-03-01', $current->find()?->date);

        $this->app?->instance('request', Request::create('/'));

        self::assertNull($current->find());
    }

    /**
     * Test that nested versions apply innermost first and each is restored once
     * its callback returns.
     *
     * @return void
     */
    public function testNestedVersionsApplyInnermostAndRestore(): void
    {
        $current = new CurrentApiVersion;

        $this->bindRequestUnder('2027-03-01');

        $seen = $current->using('2026-01-01', static fn (): array => [
            $current->get()->date,
            $current->using('2028-01-01', static fn (): string => $current->get()->date),
            $current->get()->date,
            $current->using(null, static fn (): ?ApiVersion => $current->find()),
        ]);

        self::assertSame(['2026-01-01', '2028-01-01', '2026-01-01', null], $seen);
        self::assertSame('2027-03-01', $current->get()->date);
    }

    /**
     * Test that a version set for a callback that fails is restored.
     *
     * @return void
     */
    public function testVersionIsRestoredWhenTheCallbackFails(): void
    {
        $current = new CurrentApiVersion;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed.');

        try {
            $current->using('2027-03-01', static fn () => throw new \RuntimeException('Failed.'));
        } finally {
            self::assertNull($current->find());
        }
    }

    /**
     * Test that a date no version is published under is refused before the
     * callback runs.
     *
     * @return void
     */
    public function testUnpublishedVersionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No API version is published as [2027-03-02].');

        (new CurrentApiVersion)->using('2027-03-02', static fn () => self::fail('The callback ran.'));
    }

    /**
     * Test that a staged or retired version can be set explicitly.
     *
     * @return void
     */
    public function testStagedAndRetiredVersionsCanBeSet(): void
    {
        $current = new CurrentApiVersion;

        self::assertSame('2028-01-01', $current->using('2028-01-01', static fn (): string => $current->get()->date));
        self::assertSame('2026-01-01', $current->using('2026-01-01', static fn (): string => $current->get()->date));
    }

    /**
     * Bind a request carrying the version published under the given date.
     *
     * @param  string  $date
     * @return void
     */
    private function bindRequestUnder(string $date): void
    {
        $request = Request::create('/');
        $request->attributes->set(ApiVersion::class, VersioningSettings::registry()->get($date));

        $this->app?->instance('request', $request);
    }
}
