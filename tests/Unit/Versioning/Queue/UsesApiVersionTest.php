<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Queue;

use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Queue\UsesApiVersion;
use Tests\Fixtures\Jobs\ApiVersionRecordingJob;
use Tests\TestCase;

/**
 * Tests for the job middleware running a job under its recorded API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(UsesApiVersion::class)]
final class UsesApiVersionTest extends TestCase
{
    /**
     * Publish a retired and a current version.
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
            ['date' => '2027-01-01'],
        ]);
    }

    /**
     * Test that a queued job runs under the version recorded at dispatch, a
     * retired one included, and the version around it is restored.
     *
     * @return void
     */
    public function testQueuedJobRunsUnderItsRecordedVersion(): void
    {
        $job = $this->queued(['apiVersion' => '2026-01-01']);

        $seen = ApiVersion::using('2027-01-01', function () use ($job): array {
            $seen = [$this->runThrough($job), ApiVersion::find()?->date];

            try {
                (new UsesApiVersion)->handle($job, static fn (): never => throw new \RuntimeException('Failed.'));
            } catch (\Throwable) {
                $seen[] = ApiVersion::find()?->date;
            }

            return $seen;
        });

        self::assertSame(['2026-01-01', '2027-01-01', '2027-01-01'], $seen);
    }

    /**
     * Test that a queued job without a recorded version runs under none, even
     * inside a version.
     *
     * @return void
     */
    public function testQueuedJobWithoutARecordedVersionRunsUnderNone(): void
    {
        $job = $this->queued([]);

        self::assertNull(ApiVersion::using('2027-01-01', fn (): ?string => $this->runThrough($job)));
    }

    /**
     * Test that a job run without the queue keeps the version around it.
     *
     * @return void
     */
    public function testJobRunWithoutTheQueueKeepsTheVersionAroundIt(): void
    {
        self::assertSame('2027-01-01', ApiVersion::using('2027-01-01', fn (): ?string => $this->runThrough(new ApiVersionRecordingJob)));
    }

    /**
     * Test that a job that cannot read its queued payload is refused.
     *
     * @return void
     */
    public function testJobWithoutItsQueuedPayloadIsRefused(): void
    {
        $job = new \stdClass;

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The [stdClass] job must use InteractsWithQueue to run under its API version.');

        (new UsesApiVersion)->handle($job, static fn (): null => null);
    }

    /**
     * Test that the recorded version is read from the queued payload alone.
     *
     * @return void
     */
    public function testRecordedVersionIsReadFromTheQueuedPayload(): void
    {
        self::assertSame('2026-01-01', UsesApiVersion::recordedFor($this->queued(['apiVersion' => '2026-01-01'])));
        self::assertNull(UsesApiVersion::recordedFor($this->queued(['apiVersion' => 20260101])));
        self::assertNull(UsesApiVersion::recordedFor(new ApiVersionRecordingJob));
        self::assertNull(UsesApiVersion::recordedFor(new \stdClass));
    }

    /**
     * Test that the payload records the version in effect, if any.
     *
     * @return void
     */
    public function testPayloadRecordsTheVersionInEffect(): void
    {
        self::assertSame([], UsesApiVersion::record());
        self::assertSame(['apiVersion' => '2027-01-01'], ApiVersion::using('2027-01-01', static fn (): array => UsesApiVersion::record()));
    }

    /**
     * Run the job through the middleware, returning the version it ran under.
     *
     * @param  \Tests\Fixtures\Jobs\ApiVersionRecordingJob  $job
     * @return string|null
     */
    private function runThrough(ApiVersionRecordingJob $job): ?string
    {
        $version = (new UsesApiVersion)->handle($job, static fn (): ?string => ApiVersion::find()?->date);

        assert($version === null || is_string($version));

        return $version;
    }

    /**
     * Build the job as the queue delivers it, with the given payload.
     *
     * @param  array<string, mixed>  $payload
     * @return \Tests\Fixtures\Jobs\ApiVersionRecordingJob
     *
     * @throws \JsonException
     * @throws \LogicException
     */
    private function queued(array $payload): ApiVersionRecordingJob
    {
        $job = new ApiVersionRecordingJob;

        $job->setJob(new SyncJob($this->app ?? throw new \LogicException('The application is not booted.'), json_encode($payload, JSON_THROW_ON_ERROR), 'sync', 'default'));

        return $job;
    }
}
