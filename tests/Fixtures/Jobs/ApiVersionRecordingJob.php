<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Queue\UsesApiVersion;

/**
 * Fixture job recording the API version each run sees, under the version
 * recorded when it was dispatched.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ApiVersionRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /** @var list<string|null> The versions the runs saw */
    public static array $seen = [];

    /**
     * Run under the version recorded at dispatch.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new UsesApiVersion];
    }

    /**
     * Record the version in effect.
     *
     * @return void
     */
    public function handle(): void
    {
        self::$seen[] = ApiVersion::find()?->date;
    }
}
