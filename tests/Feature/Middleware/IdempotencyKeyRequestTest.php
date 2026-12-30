<?php

declare(strict_types = 1);

namespace Tests\Feature\Middleware;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\UnhandledException;
use SineMacula\ApiToolkit\Http\Idempotency\Contracts\ResolvesIdempotencyContext;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use SineMacula\ApiToolkit\Providers\Registrars\MiddlewareRegistrar;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Concerns\UsesEncryptionKeys;
use Tests\Fixtures\Input\StorePayload;
use Tests\Fixtures\Middleware\BindCurrentTenant;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Support\ClosureIdempotencyContext;
use Tests\Fixtures\Support\CurrentTenant;
use Tests\Fixtures\Support\FaultyCacheStore;
use Tests\TestCase;

/**
 * Feature tests for writes made safe to retry with an Idempotency-Key.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(HandleIdempotencyKey::class)]
#[CoversClass(MiddlewareRegistrar::class)]
final class IdempotencyKeyRequestTest extends TestCase
{
    use RegistersApiExceptionHandler, UsesEncryptionKeys;

    /** @var int The number of documents created */
    private int $runs = 0;

    /** @var bool Whether the gate lets the caller create documents */
    private bool $allowed = true;

    /**
     * Set up creates behind the idempotency middleware, declared before the
     * checks that must still refuse first.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerApiExceptionHandler();

        Auth::viaRequest('header', static fn (Request $request): ?User => $request->hasHeader('X-User') ? (new User)->forceFill(['id' => (int) $request->header('X-User')]) : null);
        Config::set('auth.guards.header', ['driver' => 'header']);
        Gate::define('create-document', fn (?User $user): bool => $this->allowed);

        $create = function (): JsonResponse {
            $this->runs++;

            return new JsonResponse(['run' => $this->runs], 201);
        };

        Route::post('/plain', $create);
        Route::post('/documents', $create)->middleware('idempotent');
        Route::post('/keys', fn (): JsonResponse => new JsonResponse(['secret' => 'sk_live_' . ++$this->runs], 201, ['Location' => '/keys/' . $this->runs]))
            ->middleware('idempotent');
        Route::post('/payments', $create)->middleware(['idempotent', 'idempotent:required']);
        Route::post('/validated', fn (Request $request): JsonResponse => new JsonResponse(['title' => StorePayload::from($request)->title], 201))->middleware('idempotent');
        Route::post('/limited', $create)->middleware(['idempotent', 'throttle:1,1']);
        Route::post('/gated', $create)->middleware(['idempotent', 'can:create-document']);
        Route::post('/accounts', $create)->middleware(['idempotent', 'auth:header']);
        Route::post('/workspaces', fn (): JsonResponse => new JsonResponse(['run' => ++$this->runs, 'tenant' => app(CurrentTenant::class)->organizationId], 201))
            ->middleware(['auth:header', BindCurrentTenant::class, 'idempotent']);
    }

    /**
     * Test that a route without the middleware runs every time, with or without
     * the header.
     *
     * @return void
     */
    public function testRouteWithoutTheMiddlewareIsUntouched(): void
    {
        $this->send('/plain', 'key-1')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->send('/plain', 'key-1')->assertCreated()->assertJsonPath('run', 2);
        $this->send('/plain')->assertCreated()->assertJsonPath('run', 3);
    }

    /**
     * Test that an unavailable store refuses a write sending a key as a 503
     * without running it, and lets one without a key run.
     *
     * @return void
     */
    public function testUnavailableStoreRefusesAWriteSendingAKey(): void
    {
        assert($this->app !== null);

        FaultyCacheStore::failingAcquisitions($this->app, 'faulty');

        Config::set('api-toolkit.idempotency.store', 'faulty');

        $this->send('/documents', 'key-1')->assertStatus(503)->assertJsonPath('error.code', 10112);

        self::assertSame(0, $this->runs);

        $this->send('/documents')->assertCreated();
    }

    /**
     * Test that a retry is answered with the first response, marked as
     * replayed, without running again.
     *
     * @return void
     */
    public function testRetryIsAnsweredWithTheFirstResponse(): void
    {
        $this->send('/documents', 'key-1')->assertCreated()->assertJsonPath('run', 1)->assertHeaderMissing('Idempotent-Replayed');
        $this->send('/documents', 'key-1')->assertCreated()->assertJsonPath('run', 1)->assertHeader('Idempotent-Replayed', 'true');

        self::assertSame(1, $this->runs);
    }

    /**
     * Test that a retry is answered with the first response when it is kept
     * encrypted.
     *
     * @return void
     */
    public function testEncryptedResponseIsReplayed(): void
    {
        $this->useEncryptionKey('a');

        Config::set('api-toolkit.idempotency.encrypt', true);

        $first = $this->send('/keys', 'key-1')->assertCreated();

        $this->send('/keys', 'key-1')
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Location', '/keys/1')
            ->assertContent((string) $first->baseResponse->getContent());

        self::assertSame(1, $this->runs);
    }

    /**
     * Test that a retry whose kept response no key decrypts is answered with
     * the unhandled error, reported once, without running again.
     *
     * @return void
     */
    public function testUndecryptableResponseAnswersA500(): void
    {
        /** @var \ArrayObject<int, \Throwable> $reported */
        $reported = new \ArrayObject;

        $this->exceptionConfiguration()->report(static function (\Throwable $exception) use ($reported): void {
            $reported->append($exception);
        });

        $this->useEncryptionKey('a');

        Config::set('api-toolkit.idempotency.encrypt', true);

        $this->send('/keys', 'key-1')->assertCreated();

        $this->useEncryptionKey('b');

        $this->send('/keys', 'key-1')
            ->assertStatus(500)
            ->assertJsonPath('error.code', UnhandledException::getInternalErrorCode())
            ->assertJsonPath('error.title', 'Unknown Error');

        self::assertSame(1, $this->runs);
        self::assertCount(1, $reported);
        self::assertInstanceOf(IdempotencyStoreException::class, $reported[0]);
    }

    /**
     * Test that a replayed body is pretty-printed only where the first request
     * asked for it, the query being part of the request.
     *
     * @return void
     */
    public function testReplayedBodyIsPrettyPrintedAsRequested(): void
    {
        $this->send('/documents?pretty=true', 'key-1')->assertCreated();

        $replay = $this->send('/documents?pretty=true', 'key-1')->assertHeader('Idempotent-Replayed', 'true');

        self::assertSame(json_encode(['run' => 1], JSON_PRETTY_PRINT), $replay->baseResponse->getContent());

        $this->send('/documents', 'key-1')->assertStatus(422)->assertJsonPath('error.code', 10120);
    }

    /**
     * Test that a required key that is missing is refused, even where another
     * occurrence of the middleware leaves it optional.
     *
     * @return void
     */
    public function testMissingRequiredKeyIsRefused(): void
    {
        $this->send('/payments')
            ->assertStatus(400)
            ->assertJsonPath('error.code', 10117)
            ->assertJsonPath('error.title', 'Idempotency Key Required')
            ->assertJsonPath('error.detail', 'This request must send an Idempotency-Key header, please send a new unique key with it');

        self::assertSame(0, $this->runs);
    }

    /**
     * Test that an invalid key is refused.
     *
     * @return void
     */
    public function testInvalidKeyIsRefused(): void
    {
        $this->send('/documents', str_repeat('k', 256))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 10118)
            ->assertJsonPath('error.title', 'Invalid Idempotency Key')
            ->assertJsonPath('error.detail', 'The Idempotency-Key header must be a single value of 1 to 255 printable ASCII characters');
    }

    /**
     * Test that a key held by a request still running is refused as in use.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testKeyInUseIsRefused(): void
    {
        $request = Request::create('/documents', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => 'key-1']);
        $key     = IdempotencyKey::fromRequest($request);

        self::assertNotNull($key);
        self::assertNotNull((new IdempotencyStore)->acquire($this->scopeOf($request, $key)));

        $this->send('/documents', 'key-1')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 10119)
            ->assertJsonPath('error.title', 'Idempotency Key In Use')
            ->assertJsonPath('error.detail', 'A request with this Idempotency-Key is still being processed, please retry it shortly');
    }

    /**
     * Test that a key reused for a different request is refused.
     *
     * @return void
     */
    public function testReusedKeyIsRefused(): void
    {
        $this->send('/documents', 'key-1')->assertCreated();

        $this->send('/documents', 'key-1', ['title' => 'Final'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 10120)
            ->assertJsonPath('error.title', 'Idempotency Key Reused')
            ->assertJsonPath('error.detail', 'This Idempotency-Key was already used for a different request, please send a new key');
    }

    /**
     * Test that a failed validation keeps nothing, so the corrected request
     * runs under the same key.
     *
     * @return void
     */
    public function testFailedValidationKeepsNothing(): void
    {
        $this->send('/validated', 'key-1', [])->assertStatus(422)->assertJsonPath('error.code', 10106);
        $this->send('/validated', 'key-1', ['title' => 'Draft'])->assertCreated()->assertJsonPath('title', 'Draft');
    }

    /**
     * Test that a rate limit declared after the middleware still refuses a
     * retry, which is never replayed past it.
     *
     * @return void
     */
    public function testRateLimitRefusesARetryFirst(): void
    {
        $this->send('/limited', 'key-1')->assertCreated();
        $this->send('/limited', 'key-1')->assertStatus(429)->assertHeaderMissing('Idempotent-Replayed');
    }

    /**
     * Test that an authorization gate declared after the middleware still
     * refuses a retry once access is withdrawn.
     *
     * @return void
     */
    public function testGateRefusesARetryFirst(): void
    {
        $this->send('/gated', 'key-1')->assertCreated();

        $this->allowed = false;

        $this->send('/gated', 'key-1')->assertStatus(403);

        $this->allowed = true;

        $this->send('/gated', 'key-1')->assertHeader('Idempotent-Replayed', 'true');
    }

    /**
     * Test that the key is scoped to the user a guard declared after the
     * middleware authenticates, not to a guest sharing their IP.
     *
     * @return void
     */
    public function testKeyIsScopedToTheUserTheRouteAuthenticates(): void
    {
        $this->send('/accounts', 'key-1')->assertStatus(401);

        $this->send('/accounts', 'key-1', headers: ['X-User' => '1'])->assertCreated()->assertJsonPath('run', 1);
        $this->send('/accounts', 'key-1', headers: ['X-User' => '2'])->assertCreated()->assertJsonPath('run', 2);
        $this->send('/accounts', 'key-1', headers: ['X-User' => '1'])->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('run', 1);
    }

    /**
     * Test that the key is scoped to the tenant the route acts in, selected by
     * middleware declared before it, so one user's retry in another tenant runs
     * there rather than replaying the first tenant's response.
     *
     * @return void
     */
    public function testKeyIsScopedToTheTenantTheRouteActsIn(): void
    {
        $this->bindTenantContext();

        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '1'])->assertCreated()->assertJsonPath('run', 1)->assertJsonPath('tenant', 1);
        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '2'])->assertCreated()->assertJsonPath('run', 2)->assertJsonPath('tenant', 2);
        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '1'])
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('run', 1)
            ->assertJsonPath('tenant', 1);
    }

    /**
     * Test that a key held by a request still running in one tenant is refused
     * there but not in another.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testLockHeldInOneTenantDoesNotRefuseAnother(): void
    {
        $this->bindTenantContext();

        $request = Request::create('/workspaces', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => 'key-1']);
        $key     = IdempotencyKey::fromRequest($request);

        self::assertNotNull($key);

        $request->setUserResolver(static fn (): User => (new User)->forceFill(['id' => 1]));
        app()->instance(CurrentTenant::class, new CurrentTenant(1));

        $lock = (new IdempotencyStore)->acquire($this->scopeOf($request, $key));

        self::assertNotNull($lock);

        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '1'])->assertStatus(409)->assertJsonPath('error.code', 10119);
        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '2'])->assertCreated()->assertJsonPath('tenant', 2);

        $lock->release();

        $this->send('/workspaces', 'key-1', headers: ['X-User' => '1', 'X-Tenant' => '1'])->assertCreated()->assertJsonPath('tenant', 1);
    }

    /**
     * Bind the context resolver naming the tenant the request acts in.
     *
     * @return void
     */
    private function bindTenantContext(): void
    {
        app()->instance(ResolvesIdempotencyContext::class, new ClosureIdempotencyContext(static fn (): array => [app(CurrentTenant::class)->organizationId]));
    }

    /**
     * Derive the scope of the request's key.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey  $key
     * @return string
     */
    private function scopeOf(Request $request, IdempotencyKey $key): string
    {
        return app(IdempotencyScope::class)->of($request, $key);
    }

    /**
     * Send a JSON create with the given key, body and headers.
     *
     * @param  string  $uri
     * @param  string|null  $key
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $uri, ?string $key = null, array $body = ['title' => 'Draft'], array $headers = []): TestResponse
    {
        // Each request authenticates afresh, as it would in its own process
        Auth::forgetGuards();

        return $this->postJson($uri, $body, $key === null ? $headers : ['Idempotency-Key' => $key, ...$headers]);
    }
}
