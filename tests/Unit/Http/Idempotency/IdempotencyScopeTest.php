<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope;
use Tests\Fixtures\Models\User;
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

        return IdempotencyScope::of($request, $key);
    }

    /**
     * Build a write sending the key from the given IP, user and session, and
     * the session cookie naming the given id.
     *
     * @param  string  $key
     * @param  string  $ip
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @param  \Illuminate\Session\Store|null  $session
     * @param  string|null  $cookie
     * @return \Illuminate\Http\Request
     */
    private function request(string $key, string $ip = '10.0.0.1', ?Authenticatable $user = null, ?Store $session = null, ?string $cookie = null): Request
    {
        $cookies = $cookie === null ? [] : [self::SESSION => $cookie];
        $request = Request::create('/documents', 'POST', cookies: $cookies, server: ['REMOTE_ADDR' => $ip, 'HTTP_IDEMPOTENCY_KEY' => $key]);

        $request->setUserResolver(static fn (): ?Authenticatable => $user);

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
