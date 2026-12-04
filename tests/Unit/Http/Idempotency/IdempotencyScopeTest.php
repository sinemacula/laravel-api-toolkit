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
     * Test that a guest with a started session is scoped to it, whatever their
     * IP.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testGuestWithASessionIsScopedToIt(): void
    {
        $session = $this->sessionStore(true);
        $scope   = $this->scope($this->request('key-1', session: $session));

        self::assertSame($scope, $this->scope($this->request('key-1', '10.0.0.2', session: $session)));
        self::assertNotSame($scope, $this->scope($this->request('key-1', session: $this->sessionStore(true))));
        self::assertNotSame($scope, $this->scope($this->request('key-1')));
    }

    /**
     * Test that a guest without a started session is scoped to their IP.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testGuestWithoutASessionIsScopedToTheirIp(): void
    {
        $scope = $this->scope($this->request('key-1'));

        self::assertSame($scope, $this->scope($this->request('key-1', session: $this->sessionStore(false))));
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
     * Build a write sending the key from the given IP, user and session.
     *
     * @param  string  $key
     * @param  string  $ip
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @param  \Illuminate\Session\Store|null  $session
     * @return \Illuminate\Http\Request
     */
    private function request(string $key, string $ip = '10.0.0.1', ?Authenticatable $user = null, ?Store $session = null): Request
    {
        $request = Request::create('/documents', 'POST', server: ['REMOTE_ADDR' => $ip, 'HTTP_IDEMPOTENCY_KEY' => $key]);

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
     * Build a session with a fresh id, started or not.
     *
     * @param  bool  $started
     * @return \Illuminate\Session\Store
     */
    private function sessionStore(bool $started): Store
    {
        $session = new Store('session', new ArraySessionHandler(1));

        if ($started) {
            $session->start();
        }

        return $session;
    }
}
