<?php

declare(strict_types = 1);

namespace Tests\Unit\Testing\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversTrait;
use SineMacula\ApiToolkit\Testing\Concerns\InteractsWithApiVersions;
use Tests\TestCase;

/**
 * Tests for sending a test's requests under an API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversTrait(InteractsWithApiVersions::class)]
final class InteractsWithApiVersionsTest extends TestCase
{
    use InteractsWithApiVersions;

    /**
     * Test that the requests that follow name the version in the configured
     * header.
     *
     * @return void
     */
    public function testRequestsNameTheVersionInTheConfiguredHeader(): void
    {
        Config::set('api-toolkit.versioning.header', 'X-Api-Version');

        Route::get('/echo', static fn (Request $request): array => $request->headers->all());

        $this->withApiVersion('2027-03-01')->getJson('/echo')
            ->assertJsonPath('x-api-version', ['2027-03-01'])
            ->assertJsonMissingPath('api-version');
    }
}
