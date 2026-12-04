<?php

declare(strict_types = 1);

namespace Tests\Feature\Middleware;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException;
use SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException;
use SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion;
use SineMacula\ApiToolkit\Providers\Registrars\MiddlewareRegistrar;
use SineMacula\ApiToolkit\Testing\Concerns\InteractsWithApiVersions;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\TestCase;

/**
 * Feature tests for API version negotiation through the HTTP kernel.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResolveApiVersion::class)]
#[CoversClass(MiddlewareRegistrar::class)]
#[CoversClass(ApiVersionRequiredException::class)]
#[CoversClass(UnsupportedApiVersionException::class)]
#[CoversClass(RetiredApiVersionException::class)]
#[CoversTrait(InteractsWithApiVersions::class)]
final class ApiVersionNegotiationTest extends TestCase
{
    use InteractsWithApiVersions, RegistersApiExceptionHandler;

    /**
     * Set up api routes reading the version in effect, one of them removed by
     * the newest version.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-06-01', 'UTC'));

        $this->registerApiExceptionHandler();

        Route::middleware('api')->group(static function (): void {
            Route::get('/versions', static fn (): JsonResponse => new JsonResponse(['version' => ApiVersion::current()->date]));
            Route::get('/reports/legacy', static fn (): JsonResponse => new JsonResponse(['version' => ApiVersion::current()->date]))->name('reports.legacy');
        });
    }

    /**
     * Test that the action runs under the version the request names, which the
     * response names and varies on.
     *
     * @return void
     */
    public function testActionRunsUnderTheNamedVersion(): void
    {
        $this->withApiVersion('2026-01-01')->getJson('/versions')
            ->assertOk()
            ->assertJsonPath('version', '2026-01-01')
            ->assertHeader('Api-Version', '2026-01-01')
            ->assertHeader('Vary', 'Api-Version');
    }

    /**
     * Test that a request naming no version is refused in the current error
     * contract, kept from every cache and naming no version.
     *
     * @return void
     */
    public function testRequestNamingNoVersionIsRefused(): void
    {
        $this->getJson('/versions')
            ->assertStatus(400)
            ->assertJsonPath('error.code', 10202)
            ->assertJsonPath('error.title', 'API Version Required')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Api-Version')
            ->assertHeaderMissing('Vary');
    }

    /**
     * Test that a request naming an unpublished version is refused.
     *
     * @return void
     */
    public function testUnpublishedVersionIsRefused(): void
    {
        $this->withApiVersion('2026-02-01')->getJson('/versions')
            ->assertStatus(400)
            ->assertJsonPath('error.code', 10203)
            ->assertJsonPath('error.title', 'Unsupported API Version')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Api-Version');
    }

    /**
     * Test that a request naming a retired version is refused as gone.
     *
     * @return void
     */
    public function testRetiredVersionIsGone(): void
    {
        $this->withApiVersion('2025-01-01')->getJson('/versions')
            ->assertStatus(410)
            ->assertJsonPath('error.code', 10204)
            ->assertJsonPath('error.title', 'Retired API Version')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Api-Version');
    }

    /**
     * Test that an operation the version removed is not found, in an error that
     * still names the version.
     *
     * @return void
     */
    public function testRemovedOperationIsNotFoundUnderTheVersion(): void
    {
        $this->withApiVersion('2027-01-01')->getJson('/reports/legacy')
            ->assertNotFound()
            ->assertJsonPath('error.code', 10103)
            ->assertHeader('Api-Version', '2027-01-01');

        $this->withApiVersion('2026-01-01')->getJson('/reports/legacy')
            ->assertOk()
            ->assertJsonPath('version', '2026-01-01');
    }

    /**
     * Enable versioning with a retired, a released and a removing version.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    protected function defineEnvironment(mixed $app): void
    {
        parent::defineEnvironment($app);

        assert($app instanceof Application);

        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');

        $config->set('api-toolkit.versioning.enabled', true);
        $config->set('api-toolkit.versioning.versions', [
            ['date' => '2025-01-01', 'retired' => true],
            ['date' => '2026-01-01'],
            ['date' => '2027-01-01', 'changes' => [RemoveLegacyReports::class]],
        ]);
    }
}
