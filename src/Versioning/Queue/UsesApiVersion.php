<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Queue;

use Illuminate\Contracts\Queue\Job;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Job middleware running a queued job under the API version in effect when it
 * was dispatched, restoring the previous one afterwards.
 *
 * The version is recorded in every job's payload; a job run without the queue
 * keeps the version around it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class UsesApiVersion
{
    /** @var string The payload key the version is recorded under */
    public const string PAYLOAD_KEY = 'apiVersion';

    /**
     * Run the job under its recorded version, or none.
     *
     * @param  object  $job
     * @param  \Closure(object): mixed  $next
     * @return mixed
     *
     * @throws \LogicException
     */
    public function handle(object $job, \Closure $next): mixed
    {
        if (!property_exists($job, 'job')) {
            throw new \LogicException(sprintf('The [%s] job must use InteractsWithQueue to run under its API version.', $job::class));
        }

        if (!$job->job instanceof Job) {
            return $next($job);
        }

        return ApiVersion::using(self::recordedFor($job), static fn (): mixed => $next($job));
    }

    /**
     * Return the version recorded when the given job was dispatched, if any.
     *
     * @param  object  $job
     * @return string|null
     */
    public static function recordedFor(object $job): ?string
    {
        $queued  = property_exists($job, 'job') ? $job->job : null;
        $version = $queued instanceof Job ? $queued->payload()[self::PAYLOAD_KEY] ?? null : null;

        return is_string($version) ? $version : null;
    }

    /**
     * Return the payload entry recording the version in effect, if any.
     *
     * @return array<string, string>
     */
    public static function record(): array
    {
        $version = ApiVersion::find();

        return $version === null ? [] : [self::PAYLOAD_KEY => $version->date];
    }
}
