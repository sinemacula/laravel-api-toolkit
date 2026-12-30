<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Middleware;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\Http\Idempotency\Contracts\ResolvesIdempotencyContext;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore;
use SineMacula\ApiToolkit\Http\Idempotency\RequestFingerprint;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Concerns\UsesEncryptionKeys;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Support\ClosureIdempotencyContext;
use Tests\Fixtures\Support\FaultyCacheStore;
use Tests\TestCase;

/**
 * Tests for the HandleIdempotencyKey middleware.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(HandleIdempotencyKey::class)]
final class HandleIdempotencyKeyTest extends TestCase
{
    use UsesEncryptionKeys;

    /** The body of the reference write */
    private const string BODY = '{"title":"Draft"}';

    /** @var int The number of times the action has run */
    private int $runs = 0;

    /** @var int The number of times the context has been resolved */
    private int $resolutions = 0;

    /**
     * Set up short lifetimes and the headers replayed beside Content-Type.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.idempotency.ttl', 60);
        Config::set('api-toolkit.idempotency.lock_timeout', 5);
        Config::set('api-toolkit.idempotency.replayed_headers', ['Location']);
    }

    /**
     * Provide the methods that never send a key.
     *
     * @return iterable<string, array{string}>
     */
    public static function otherMethodProvider(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'OPTIONS' => ['OPTIONS'];
    }

    /**
     * Test that other methods run every time, required key or not.
     *
     * @param  string  $method
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('otherMethodProvider')]
    public function testOtherMethodsPassUntouched(string $method): void
    {
        $this->handle(self::request($method), null, HandleIdempotencyKey::REQUIRED);
        $this->handle(self::request($method, null), null, HandleIdempotencyKey::REQUIRED);

        self::assertSame(2, $this->runs);
    }

    /**
     * Test that each write method accepts a key.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testEveryWriteMethodAcceptsAKey(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->handle(self::request($method, $method));
            $this->handle(self::request($method, $method));
        }

        self::assertSame(4, $this->runs);
    }

    /**
     * Test that a write without a key runs every time unless the route requires
     * one.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testWriteWithoutAKeyRunsUnlessRequired(): void
    {
        $this->handle(self::request(key: null));
        $this->handle(self::request(key: null));

        self::assertSame(2, $this->runs);

        $this->expectException(IdempotencyKeyRequiredException::class);

        $this->handle(self::request(key: null), null, HandleIdempotencyKey::REQUIRED);
    }

    /**
     * Test that an invalid key is refused before the action runs, even where a
     * key is optional.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testInvalidKeyIsRefused(): void
    {
        try {
            $this->handle(self::request(key: "key\t1"));

            self::fail('The invalid key was accepted.');
        } catch (InvalidIdempotencyKeyException) {
            self::assertSame(0, $this->runs);
        }
    }

    /**
     * Test that a retry replays the first response's status, kept headers and
     * body, marked as replayed, without running the action again.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testRetryReplaysTheFirstResponseWithoutRunning(): void
    {
        $first = $this->handle(self::request());
        $retry = $this->handle(self::request());

        self::assertSame(1, $this->runs);
        self::assertFalse($first->headers->has('Idempotent-Replayed'));
        self::assertSame(201, $retry->getStatusCode());
        self::assertSame('{"run":1}', $retry->getContent());
        self::assertSame('/documents/1', $retry->headers->get('Location'));
        self::assertSame('application/json', $retry->headers->get('Content-Type'));
        self::assertSame('true', $retry->headers->get('Idempotent-Replayed'));
        self::assertFalse($retry->headers->has('X-Run'));
    }

    /**
     * Test that the Content-Type is replayed when no other header is.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testContentTypeIsAlwaysReplayed(): void
    {
        Config::set('api-toolkit.idempotency.replayed_headers', []);

        $this->handle(self::request());

        $retry = $this->handle(self::request());

        self::assertSame('application/json', $retry->headers->get('Content-Type'));
        self::assertFalse($retry->headers->has('Location'));
    }

    /**
     * Provide writes that reuse the reference write's key for another request.
     *
     * @return iterable<string, array{\Closure(): \Illuminate\Http\Request}>
     */
    public static function otherRequestProvider(): iterable
    {
        yield 'another method' => [static fn (): Request => self::request('PUT')];
        yield 'another path' => [static fn (): Request => self::request(uri: '/drafts')];
        yield 'another query' => [static fn (): Request => self::request(uri: '/documents?notify=1')];
        yield 'another body' => [static fn (): Request => self::request(body: '{"title":"Final"}')];
        yield 'another media type' => [static fn (): Request => self::request(server: ['CONTENT_TYPE' => 'application/vnd.api+json'])];
        yield 'another If-Match' => [static fn (): Request => self::request(server: ['HTTP_IF_MATCH' => 'W/"b"'])];
    }

    /**
     * Test that a key reused for another request is refused without running the
     * action.
     *
     * @param  \Closure(): \Illuminate\Http\Request  $other
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('otherRequestProvider')]
    public function testKeyReusedForAnotherRequestIsRefused(\Closure $other): void
    {
        $this->handle(self::request());

        try {
            $this->handle($other());

            self::fail('The reused key was accepted.');
        } catch (IdempotencyKeyReusedException) {
            self::assertSame(1, $this->runs);
        }
    }

    /**
     * Test that a key held by a request still running is refused as in use.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testKeyHeldByARunningRequestIsRefusedAsInUse(): void
    {
        $this->holdLock(self::request());

        try {
            $this->handle(self::request());

            self::fail('The held key was accepted.');
        } catch (IdempotencyKeyInUseException) {
            self::assertSame(0, $this->runs);
        }
    }

    /**
     * Test that a response kept while the key's lock is held is answered, not
     * refused as in use.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testResponseKeptWhileTheLockIsHeldIsAnswered(): void
    {
        $this->handle(self::request());
        $this->holdLock(self::request());

        self::assertSame('{"run":1}', $this->handle(self::request())->getContent());

        $this->expectException(IdempotencyKeyReusedException::class);

        $this->handle(self::request(body: '{"title":"Final"}'));
    }

    /**
     * Test that a lock outliving its timeout is taken over by the next request.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testExpiredLockIsTakenOver(): void
    {
        $this->holdLock(self::request());

        $this->travel(6)->seconds();

        $this->handle(self::request());

        self::assertSame(1, $this->runs);
    }

    /**
     * Test that the same key from another caller runs the action for each.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testSameKeyFromAnotherCallerRunsAgain(): void
    {
        $this->handle(self::request(user: (new User)->forceFill(['id' => 1])));
        $this->handle(self::request(user: (new User)->forceFill(['id' => 2])));
        $this->handle(self::request());
        $this->handle(self::request(server: ['REMOTE_ADDR' => '10.0.0.2']));

        self::assertSame(4, $this->runs);
    }

    /**
     * Test that the same key sent by the same user acting as another principal
     * runs the action again, and each principal's retry replays its own run.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testSameKeyActingAsAnotherPrincipalRunsAgain(): void
    {
        assert($this->app !== null);

        $middleware = $this->app->make(HandleIdempotencyKey::class);

        $this->bindContext(static fn (Request $request): array => [$request->attributes->get('principal')]);

        $middleware->handle(self::actingAsPrincipal('first'), $this->created(...));
        $middleware->handle(self::actingAsPrincipal('second'), $this->created(...));

        $retry = $middleware->handle(self::actingAsPrincipal('first'), $this->created(...));

        self::assertSame(2, $this->runs);
        self::assertSame('{"run":1}', $retry->getContent());
        self::assertSame('true', $retry->headers->get('Idempotent-Replayed'));
    }

    /**
     * Test that a context resolver that throws fails the request before its key
     * is held or the action runs, leaving the key free for the next attempt.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testContextResolverFailureHoldsNothing(): void
    {
        $this->bindContext(static fn (): never => throw new \RuntimeException('Unresolved.'));

        try {
            $this->handle(self::request());

            self::fail('The resolver failure was swallowed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Unresolved.', $exception->getMessage());
        }

        $this->bindContext(static fn (): array => ['principal']);

        self::assertSame(0, $this->runs);
        self::assertNull((new IdempotencyStore)->find($this->scopeOf(self::request())));
        $lock = $this->acquire(self::request());

        self::assertNotNull($lock);

        $lock->release();

        $this->handle(self::request());

        self::assertSame('true', $this->handle(self::request())->headers->get('Idempotent-Replayed'));
        self::assertSame(1, $this->runs);
    }

    /**
     * Test that requests the middleware passes never resolve the context, and a
     * later occurrence does not resolve it again.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testPassingRequestsNeverResolveTheContext(): void
    {
        $this->bindContext(function (): array {
            $this->resolutions++;

            return [];
        });

        $this->handle(self::request('GET'));
        $this->handle(self::precognitive());
        $this->handle(self::request(key: null));

        self::assertSame(0, $this->resolutions);

        $this->handle(self::request(), fn (Request $request): SymfonyResponse => $this->handle($request));

        self::assertSame(1, $this->resolutions);
    }

    /**
     * Test that a response that is not kept leaves the key free, so a retry
     * runs the action again.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testResponseNotKeptLeavesTheKeyFree(): void
    {
        Exceptions::fake();

        $failure = function (): Response {
            $this->runs++;

            return new Response('', 500);
        };

        $this->handle(self::request(), $failure);
        $this->handle(self::request(), $failure);

        self::assertSame(2, $this->runs);
        self::assertNotNull($this->acquire(self::request()));
        Exceptions::assertNothingReported();
    }

    /**
     * Test that a client error the action answers is replayed.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testClientErrorFromTheActionIsReplayed(): void
    {
        $missing = fn (): Response => new Response('missing ' . ++$this->runs, 404);

        $this->handle(self::request(), $missing);

        $retry = $this->handle(self::request(), $missing);

        self::assertSame(404, $retry->getStatusCode());
        self::assertSame('missing 1', $retry->getContent());
    }

    /**
     * Test that an action that throws leaves the key free.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testActionThatThrowsLeavesTheKeyFree(): void
    {
        try {
            $this->handle(self::request(), static fn (): never => throw new \RuntimeException('Failed.'));

            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Failed.', $exception->getMessage());
        }

        $this->handle(self::request());

        self::assertSame(1, $this->runs);
    }

    /**
     * Provide stores that fail before the action, with the failure thrown.
     *
     * @return iterable<string, array{\Closure(\Illuminate\Contracts\Foundation\Application, string): void, string}>
     */
    public static function unavailableStoreProvider(): iterable
    {
        yield 'making the lock' => [FaultyCacheStore::failingLocks(...), FaultyCacheStore::LOCK_FAILURE];
        yield 'taking the lock' => [FaultyCacheStore::failingAcquisitions(...), FaultyCacheStore::LOCK_FAILURE];
        yield 'reading the kept response' => [FaultyCacheStore::failingReads(...), FaultyCacheStore::READ_FAILURE];
    }

    /**
     * Test that a store failing before the action refuses the request as
     * unavailable without running it, and reports the failure.
     *
     * @param  \Closure(\Illuminate\Contracts\Foundation\Application, string): void  $install
     * @param  string  $failure
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    #[DataProvider('unavailableStoreProvider')]
    public function testUnavailableStoreRefusesTheRequestWithoutRunning(\Closure $install, string $failure): void
    {
        $this->useFaultyStore($install);

        try {
            $this->handle(self::request());

            self::fail('The store failure was swallowed.');
        } catch (ServiceUnavailableException $exception) {
            self::assertSame($failure, $exception->getPrevious()?->getMessage());
        }

        self::assertSame(0, $this->runs);

        Exceptions::assertReported(static fn (\RuntimeException $exception): bool => $exception->getMessage() === $failure);
    }

    /**
     * Test that a store failing to read leaves the key free.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testStoreReadFailureLeavesTheKeyFree(): void
    {
        $this->useFaultyStore(FaultyCacheStore::failingReads(...));

        try {
            $this->handle(self::request());

            self::fail('The read failure was swallowed.');
        } catch (ServiceUnavailableException) {
            $this->holdLock(self::request());
        }
    }

    /**
     * Test that replayed headers configured to include Set-Cookie fail before
     * the action runs, never after it.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testMisconfiguredReplayedHeadersFailBeforeTheActionRuns(): void
    {
        Config::set('api-toolkit.idempotency.replayed_headers', ['Set-Cookie']);

        $this->expectException(InvalidConfigurationException::class);

        $this->handle(self::request(), static fn (): never => self::fail('The action ran.'));
    }

    /**
     * Test that a kept response stops being replayed once its lifetime ends.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testReplayStopsOnceTheLifetimeEnds(): void
    {
        $this->handle(self::request());

        $this->travel(61)->seconds();

        self::assertSame('{"run":2}', $this->handle(self::request())->getContent());
    }

    /**
     * Test that the response to the first request to complete is the one kept.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testFirstResponseToCompleteIsKept(): void
    {
        $request = self::request();

        $this->handle($request, function (Request $request): JsonResponse {
            $earlier = StoredResponse::capture(new Response('earlier', 201), $this->fingerprintOf($request), []);

            self::assertNotNull($earlier);

            (new IdempotencyStore)->publish($this->scopeOf($request), $earlier);

            return $this->created();
        });

        self::assertSame('earlier', $this->handle(self::request())->getContent());
    }

    /**
     * Test that a response the store fails to keep is reported and still
     * returned, and the key's lock is released.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testResponseTheStoreFailsToKeepIsReportedAndReturned(): void
    {
        $this->useFaultyStore(FaultyCacheStore::refusingWrites(...));

        self::assertSame(201, $this->handle(self::request())->getStatusCode());
        self::assertSame(201, $this->handle(self::request())->getStatusCode());
        self::assertSame(2, $this->runs);

        Exceptions::assertReported(IdempotencyStoreException::class);
    }

    /**
     * Test that a retry whose kept response no key decrypts is refused without
     * running the action again, and leaves the key free.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testUndecryptableResponseRefusesTheRetryWithoutRunning(): void
    {
        $this->keepEncryptedThenRotate();

        try {
            $this->handle(self::request());

            self::fail('The undecryptable response was answered.');
        } catch (IdempotencyStoreException $exception) {
            self::assertSame('The response kept for an idempotency key could not be read.', $exception->getMessage());
        }

        self::assertSame(1, $this->runs);
        $this->holdLock(self::request());
    }

    /**
     * Test that a retry whose kept response no key decrypts is refused while
     * the key's lock is held, leaving that lock held.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testUndecryptableResponseRefusesARetryWhileTheLockIsHeld(): void
    {
        $this->keepEncryptedThenRotate();
        $this->holdLock(self::request());

        try {
            $this->handle(self::request());

            self::fail('The undecryptable response was answered.');
        } catch (IdempotencyStoreException) {
            self::assertSame(1, $this->runs);
        }

        self::assertNull($this->acquire(self::request()));
    }

    /**
     * Test that a response that fails to encrypt is reported and returned, and
     * nothing is kept, so a retry runs again.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testEncryptionFailureIsReportedAndNothingIsKept(): void
    {
        Exceptions::fake();
        Config::set('api-toolkit.idempotency.encrypt', true);

        $encrypter = \Mockery::mock(StringEncrypter::class);

        $encrypter->shouldReceive('encryptString')->andThrow(new EncryptException('Could not encrypt the data.'));

        $this->app?->instance('encrypter', $encrypter);

        self::assertSame(201, $this->handle(self::request())->getStatusCode());
        self::assertNull((new IdempotencyStore)->find($this->scopeOf(self::request())));
        self::assertSame(201, $this->handle(self::request())->getStatusCode());
        self::assertSame(2, $this->runs);

        Exceptions::assertReported(static fn (EncryptException $exception): bool => $exception->getMessage() === 'Could not encrypt the data.');
    }

    /**
     * Test that a key reused for another request is refused when its response
     * is kept encrypted.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testEncryptedResponseToAnotherRequestIsRefused(): void
    {
        $this->useEncryptionKey('a');

        Config::set('api-toolkit.idempotency.encrypt', true);

        $this->handle(self::request());

        $this->expectException(IdempotencyKeyReusedException::class);

        $this->handle(self::request(body: '{"title":"Final"}'));
    }

    /**
     * Test that a lock release that fails is reported, not thrown.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testLockReleaseFailureIsReported(): void
    {
        $this->useFaultyStore(FaultyCacheStore::failingReleases(...));

        self::assertSame(201, $this->handle(self::request())->getStatusCode());

        Exceptions::assertReported(static fn (\RuntimeException $exception): bool => $exception->getMessage() === FaultyCacheStore::RELEASE_FAILURE);
    }

    /**
     * Test that a precognitive request runs past a kept response and a held
     * lock, and keeps nothing.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testPrecognitiveRequestNeitherReadsNorKeeps(): void
    {
        $this->handle(self::precognitive());

        $this->handle(self::request());
        $this->holdLock(self::request(body: '{"title":"Final"}'));

        $this->handle(self::precognitive());

        self::assertSame(3, $this->runs);
    }

    /**
     * Test that a key is required when any occurrence of the middleware on the
     * route requires one.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testKeyRequiredByAnyOccurrenceIsRequired(): void
    {
        $route = $this->router()->post('documents', static fn (): null => null)
            ->middleware([HandleIdempotencyKey::class, HandleIdempotencyKey::class . ':' . HandleIdempotencyKey::REQUIRED]);

        $this->expectException(IdempotencyKeyRequiredException::class);

        $this->handle(self::request(key: null, route: $route));
    }

    /**
     * Test that a key is optional when no occurrence of the middleware on the
     * route requires one, whatever the parameters it runs with.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testRouteOccurrencesDecideWhetherAKeyIsRequired(): void
    {
        $route = $this->router()->post('documents', static fn (): null => null)->middleware(HandleIdempotencyKey::class);

        $this->handle(self::request(key: null, route: $route), null, HandleIdempotencyKey::REQUIRED);

        self::assertSame(1, $this->runs);
    }

    /**
     * Test that an unknown parameter on any occurrence fails, naming the route,
     * before any key is read.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testUnknownParameterFailsNamingTheRoute(): void
    {
        $route = $this->router()->post('documents', static fn (): null => null)
            ->middleware([HandleIdempotencyKey::class . ':' . HandleIdempotencyKey::REQUIRED, HandleIdempotencyKey::class . ':optional,24h']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The idempotency middleware on the [documents] route accepts only the [required] parameter, [optional, 24h] given');

        $this->handle(self::request(key: '', route: $route));
    }

    /**
     * Test that an unknown parameter on an unrouted request fails, naming its
     * path.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testUnknownParameterOnAnUnroutedRequestFailsNamingItsPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The idempotency middleware on the [documents] route accepts only the [required] parameter, [optional] given');

        $this->handle(self::request(), null, 'optional');
    }

    /**
     * Test that a later occurrence of the middleware on the same request passes
     * it through.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testLaterOccurrencePassesThrough(): void
    {
        $nested = fn (Request $request): SymfonyResponse => $this->handle($request);

        $this->handle(self::request(), $nested);

        self::assertSame('{"run":1}', $this->handle(self::request())->getContent());
        self::assertSame(1, $this->runs);
    }

    /**
     * Run the middleware in front of the given action, by default one creating
     * a document.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  (\Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response)|null  $action
     * @param  string  ...$parameters
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    private function handle(Request $request, ?\Closure $action = null, string ...$parameters): SymfonyResponse
    {
        assert($this->app !== null);

        return $this->app->make(HandleIdempotencyKey::class)->handle($request, $action ?? $this->created(...), ...$parameters);
    }

    /**
     * Create a document, counting the run.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function created(): JsonResponse
    {
        $this->runs++;

        return new JsonResponse(['run' => $this->runs], 201, ['Location' => '/documents/' . $this->runs, 'X-Run' => (string) $this->runs]);
    }

    /**
     * Keep the reference write's response encrypted, then rotate the key past
     * every key it decrypts with.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    private function keepEncryptedThenRotate(): void
    {
        $this->useEncryptionKey('a');

        Config::set('api-toolkit.idempotency.encrypt', true);

        $this->handle(self::request());

        $this->useEncryptionKey('b');
    }

    /**
     * Take the lock on the request's key, as a request still running would.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    private function holdLock(Request $request): void
    {
        self::assertNotNull($this->acquire($request));
    }

    /**
     * Take the lock on the request's key, or return null when it is held.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Contracts\Cache\Lock|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    private function acquire(Request $request): ?Lock
    {
        return (new IdempotencyStore)->acquire($this->scopeOf($request));
    }

    /**
     * Derive the scope of the request's key.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    private function scopeOf(Request $request): string
    {
        $key = IdempotencyKey::fromRequest($request);

        self::assertNotNull($key);

        assert($this->app !== null);

        return $this->app->make(IdempotencyScope::class)->of($request, $key);
    }

    /**
     * Derive the fingerprint of the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    private function fingerprintOf(Request $request): string
    {
        return RequestFingerprint::of($request);
    }

    /**
     * Keep the idempotent responses in a faulty store the given installer
     * registers, reporting exceptions to a fake.
     *
     * @param  \Closure(\Illuminate\Contracts\Foundation\Application, string): void  $install
     * @return void
     */
    private function useFaultyStore(\Closure $install): void
    {
        assert($this->app !== null);

        $install($this->app, 'faulty');

        Config::set('api-toolkit.idempotency.store', 'faulty');

        Exceptions::fake();
    }

    /**
     * Bind the context resolver answering with the given closure.
     *
     * @param  \Closure(\Illuminate\Http\Request): array<array-key, mixed>  $resolve
     * @return void
     */
    private function bindContext(\Closure $resolve): void
    {
        $this->app?->instance(ResolvesIdempotencyContext::class, new ClosureIdempotencyContext($resolve));
    }

    /**
     * Build the reference write from one user acting as the given principal.
     *
     * @param  string  $principal
     * @return \Illuminate\Http\Request
     */
    private static function actingAsPrincipal(string $principal): Request
    {
        $request = self::request(user: (new User)->forceFill(['id' => 1]));

        $request->attributes->set('principal', $principal);

        return $request;
    }

    /**
     * Build a precognitive write sending the reference key.
     *
     * @return \Illuminate\Http\Request
     */
    private static function precognitive(): Request
    {
        $request = self::request();

        $request->attributes->set('precognitive', true);

        return $request;
    }

    /**
     * Build a JSON write, by default the reference write sending key-1 from a
     * guest.
     *
     * @param  string  $method
     * @param  string|null  $key
     * @param  string  $uri
     * @param  string  $body
     * @param  array<string, string>  $server
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @param  \Illuminate\Routing\Route|null  $route
     * @return \Illuminate\Http\Request
     */
    private static function request(
        string $method = 'POST',
        ?string $key = 'key-1',
        string $uri = '/documents',
        string $body = self::BODY,
        array $server = [],
        ?Authenticatable $user = null,
        ?Route $route = null,
    ): Request {
        $headers = $key === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key];
        $request = Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.0.0.1', ...$headers, ...$server], content: $body);

        $request->setUserResolver(static fn (): ?Authenticatable => $user);
        $request->setRouteResolver(static fn (): ?Route => $route);

        return $request;
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
