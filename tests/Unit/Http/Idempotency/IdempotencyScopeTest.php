<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Idempotency\Contracts\ResolvesIdempotencyContext;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Support\ClosureIdempotencyContext;
use Tests\TestCase;

/**
 * Tests for the IdempotencyScope class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(IdempotencyScope::class)]
final class IdempotencyScopeTest extends TestCase
{
    /** The name of the session and its cookie */
    private const string SESSION = 'session';

    /**
     * Test that a user's key is scoped to their class and identifier.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testUserKeyIsScopedToTheirClassAndIdentifier(): void
    {
        $scope = $this->scope($this->request('key-1', user: $this->user(1)));

        self::assertSame($scope, $this->scope($this->request('key-1', '10.0.0.2', $this->user(1))));
        self::assertNotSame($scope, $this->scope($this->request('key-1', user: $this->user(2))));
        self::assertNotSame($scope, $this->scope($this->request('key-1', user: new GenericUser(['id' => 1]))));
        self::assertNotSame($scope, $this->scope($this->request('key-2', user: $this->user(1))));
    }

    /**
     * Test that a guest sending their session cookie is scoped to the session,
     * whatever their IP.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testGuestSendingTheirSessionCookieIsScopedToTheSession(): void
    {
        $session = $this->sessionStore();
        $scope   = $this->scope($this->request('key-1', session: $session, cookie: $session->getId()));

        self::assertSame($scope, $this->scope($this->request('key-1', '10.0.0.2', session: $session, cookie: $session->getId())));
        self::assertNotSame($scope, $this->scope($this->request('key-1')));
    }

    /**
     * Test that a guest without a session, or with one started for a request
     * that sent no cookie naming it, is scoped to their IP, so a retry of a
     * first request that never received its cookie still matches.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testGuestWithoutTheirSessionCookieIsScopedToTheirIp(): void
    {
        $scope = $this->scope($this->request('key-1'));

        self::assertSame($scope, $this->scope($this->request('key-1', session: $this->sessionStore())));
        self::assertSame($scope, $this->scope($this->request('key-1', session: $this->sessionStore(), cookie: $this->sessionStore()->getId())));
        self::assertNotSame($scope, $this->scope($this->request('key-1', '10.0.0.2')));
        self::assertNotSame($scope, $this->scope($this->request('key-2')));
    }

    /**
     * Test that a bound context splits a caller's keys by what they act as, and
     * an empty context leaves them as unbound.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testBoundContextSplitsTheCallersKeys(): void
    {
        $unbound = $this->scope($this->request('key-1', user: $this->user(1)));

        $this->bindContext(static fn (Request $request): array => (array) $request->attributes->get('context'));

        $scope = $this->scope($this->request('key-1', user: $this->user(1), context: ['principal', 1]));

        self::assertSame($unbound, $this->scope($this->request('key-1', user: $this->user(1))));
        self::assertSame($scope, $this->scope($this->request('key-1', user: $this->user(1), context: ['principal', 1])));
        self::assertNotSame($scope, $this->scope($this->request('key-1', user: $this->user(1), context: ['principal', 2])));
        self::assertNotSame(
            $this->scope($this->request('key-1', user: $this->user(1), context: ['principal', 1, 'tenant', 1])),
            $this->scope($this->request('key-1', user: $this->user(1), context: ['principal', 1, 'tenant', 2])),
        );
        self::assertNotSame($this->scope($this->request('key-1', context: ['principal', 1])), $this->scope($this->request('key-1', context: ['principal', 2])));
    }

    /**
     * Test that a context shared by distinct callers never merges their keys.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testContextNeverMergesDistinctCallers(): void
    {
        $this->bindContext(static fn (): array => ['principal', 1]);

        $scope = $this->scope($this->request('key-1', user: $this->user(1)));

        self::assertNotSame($scope, $this->scope($this->request('key-1', user: $this->user(2))));
        self::assertNotSame($scope, $this->scope($this->request('key-1', user: new GenericUser(['id' => 1]))));
        self::assertNotSame($this->scope($this->request('key-1')), $this->scope($this->request('key-1', '10.0.0.2')));
    }

    /**
     * Test that context values are told apart by type as well as value.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testContextValuesAreTypeSensitive(): void
    {
        $this->bindContext(static fn (Request $request): array => (array) $request->attributes->get('context'));

        $scopes = array_map(fn (array $context): string => $this->scope($this->request('key-1', context: $context)), [['1'], [1], [null], [], ['1', 1, null]]);

        self::assertSame($scopes, array_unique($scopes));
    }

    /**
     * Test that the resolver is consulted on every derivation, so a binding or
     * request changed since the last one is never missed.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testContextResolverIsConsultedOnEveryCall(): void
    {
        assert($this->app !== null);

        $service = $this->app->make(IdempotencyScope::class);
        $request = $this->request('key-1', context: ['principal', 1]);
        $other   = $this->request('key-1', context: ['principal', 2]);
        $key     = IdempotencyKey::fromRequest($request);

        self::assertNotNull($key);

        $unbound = $service->of($request, $key);

        $this->bindContext(static fn (): array => ['principal', 1]);

        $first = $service->of($request, $key);

        $this->bindContext(static fn (Request $request): array => (array) $request->attributes->get('context'));

        self::assertNotSame($unbound, $first);
        self::assertSame($first, $service->of($request, $key));
        self::assertNotSame($first, $service->of($other, $key));
    }

    /**
     * Provide contexts other than a list of strings, integers or nulls.
     *
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalidContextProvider(): iterable
    {
        yield 'keyed' => [['principal' => 'p']];
        yield 'sparse' => [[1 => 'p']];
        yield 'nested' => [[['p']]];
        yield 'object' => [[new \stdClass]];
        yield 'float' => [[1.5]];
        yield 'bool' => [[false]];
    }

    /**
     * Test that a context other than a list of strings, integers or nulls is
     * refused rather than hashed.
     *
     * @param  array<array-key, mixed>  $context
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    #[DataProvider('invalidContextProvider')]
    public function testContextOtherThanAListOfScalarsIsRefused(array $context): void
    {
        $this->bindContext(static fn (): array => $context);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The [ResolvesIdempotencyContext] resolver must return a list of strings, integers or nulls.');

        $this->scope($this->request('key-1'));
    }

    /**
     * Derive the scope of the request's key.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    private function scope(Request $request): string
    {
        $key = IdempotencyKey::fromRequest($request);

        self::assertNotNull($key);

        assert($this->app !== null);

        return $this->app->make(IdempotencyScope::class)->of($request, $key);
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
     * Build a write sending the key from the given IP, user and session, the
     * session cookie naming the given id, and the context it acts in.
     *
     * @param  string  $key
     * @param  string  $ip
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @param  \Illuminate\Session\Store|null  $session
     * @param  string|null  $cookie
     * @param  array<array-key, mixed>  $context
     * @return \Illuminate\Http\Request
     */
    private function request(string $key, string $ip = '10.0.0.1', ?Authenticatable $user = null, ?Store $session = null, ?string $cookie = null, array $context = []): Request
    {
        $cookies = $cookie === null ? [] : [self::SESSION => $cookie];
        $request = Request::create('/documents', 'POST', cookies: $cookies, server: ['REMOTE_ADDR' => $ip, 'HTTP_IDEMPOTENCY_KEY' => $key]);

        $request->setUserResolver(static fn (): ?Authenticatable => $user);
        $request->attributes->set('context', $context);

        if ($session !== null) {
            $request->setLaravelSession($session);
        }

        return $request;
    }

    /**
     * Build a user with the given identifier.
     *
     * @param  int  $id
     * @return \Tests\Fixtures\Models\User
     */
    private function user(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }

    /**
     * Start a session with a fresh id.
     *
     * @return \Illuminate\Session\Store
     */
    private function sessionStore(): Store
    {
        $session = new Store(self::SESSION, new ArraySessionHandler(1));

        $session->start();

        return $session;
    }
}
