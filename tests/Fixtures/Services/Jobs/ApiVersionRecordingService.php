<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Services\Jobs;

use SineMacula\ApiToolkit\Services\Service;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Fixture service recording the API version its run and its final failure see.
 *
 * The queue bridge builds the service itself, so what each saw is held in
 * static properties for ServiceJob tests to assert.
 *
 * @extends \SineMacula\ApiToolkit\Services\Service<\SineMacula\ApiToolkit\Services\Contracts\ServiceInput, null>
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ApiVersionRecordingService extends Service
{
    /** @var list<string|null> The versions the runs and final failures saw, in order */
    public static array $seen = [];

    /**
     * Reset the recorded versions between tests.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$seen = [];
    }

    /**
     * Record the version in effect and fail the run.
     *
     * @return null
     *
     * @throws \RuntimeException
     */
    #[\Override]
    protected function handle(): null
    {
        self::$seen[] = ApiVersion::find()?->date;

        throw new \RuntimeException('The run failed.');
    }

    /**
     * Record the version in effect.
     *
     * @param  \Throwable  $exception
     * @return void
     */
    #[\Override]
    protected function onFinalFailure(\Throwable $exception): void
    {
        self::$seen[] = ApiVersion::find()?->date;
    }
}
