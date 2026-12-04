<?php

declare(strict_types = 1);

namespace Tests\Feature\Middleware;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Idempotency\RequestFingerprint;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use SineMacula\ApiToolkit\Testing\Concerns\InteractsWithApiVersions;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\TestCase;

/**
 * Feature tests for an idempotent write on a versioned API.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(HandleIdempotencyKey::class)]
#[CoversClass(RequestFingerprint::class)]
final class IdempotentVersionedWriteTest extends TestCase
{
    use InteractsWithApiVersions, RegistersApiExceptionHandler;

    /** @var int The number of times the action ran */
    private int $runs = 0;

    /**
     * Set up an idempotent api route answering with the version in effect.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-06-01', 'UTC'));

        $this->registerApiExceptionHandler();

        Route::middleware(['api', 'idempotent'])->post('/documents', function (): JsonResponse {
            $this->runs++;

            return new JsonResponse(['version' => ApiVersion::current()->date, 'run' => $this->runs], 201);
        });
    }

    /**
     * Test that a retry under the same version is replayed, with the version's
     * lifecycle headers described afresh.
     *
     * @return void
     */
    public function testRetryUnderTheSameVersionIsReplayed(): void
    {
        $this->send('2026-01-01')->assertCreated()->assertJsonPath('run', 1);

        $this->send('2026-01-01')
            ->assertCreated()
            ->assertJsonPath('version', '2026-01-01')
            ->assertJsonPath('run', 1)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertHeader('Api-Version', '2026-01-01')
            ->assertHeader('Deprecation', '@' . Carbon::parse('2027-01-01', 'UTC')->getTimestamp());

        self::assertSame(1, $this->runs);
    }

    /**
     * Test that the key reused under another version is refused rather than
     * replaying a response shaped for the first version.
     *
     * @return void
     */
    public function testKeyReusedUnderAnotherVersionIsRefused(): void
    {
        $this->send('2026-01-01')->assertCreated();

        $this->send('2027-01-01')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 10120)
            ->assertHeaderMissing('Idempotent-Replayed');

        self::assertSame(1, $this->runs);
    }

    /**
     * Enable versioning with a deprecated and a current version.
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
            ['date' => '2026-01-01', 'deprecated_at' => '2027-01-01'],
            ['date' => '2027-01-01'],
        ]);
    }

    /**
     * Send the write under the version with the same key and body.
     *
     * @param  string  $version
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $version): TestResponse
    {
        return $this->withApiVersion($version)
            ->withHeader('Idempotency-Key', 'draft-1')
            ->postJson('/documents', ['title' => 'Draft']);
    }
}
