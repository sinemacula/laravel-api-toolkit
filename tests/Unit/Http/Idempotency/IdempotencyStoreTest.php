<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use Tests\Fixtures\Support\FaultyCacheStore;
use Tests\TestCase;

/**
 * Tests for the IdempotencyStore class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(IdempotencyStore::class)]
final class IdempotencyStoreTest extends TestCase
{
    /**
     * Set up a known cache prefix and lifetimes.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.cache.prefix', 'test-prefix');
        Config::set('api-toolkit.idempotency.ttl', 60);
        Config::set('api-toolkit.idempotency.lock_timeout', 5);
    }

    /**
     * Test that a key nothing was kept for finds nothing.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testKeyWithoutAResponseFindsNothing(): void
    {
        self::assertNull((new IdempotencyStore)->find('scope'));
    }

    /**
     * Test that a published response is kept under the prefixed key until its
     * lifetime ends.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testPublishedResponseIsKeptForItsLifetime(): void
    {
        $store    = new IdempotencyStore;
        $response = $this->response('first');

        $store->publish('scope', $response);

        self::assertSame($response->toArray(), $store->find('scope')?->toArray());
        self::assertSame($response->toArray(), Cache::get('test-prefix:idempotent-response:scope'));

        $this->travel(59)->seconds();

        self::assertNotNull($store->find('scope'));

        $this->travel(2)->seconds();

        self::assertNull($store->find('scope'));
    }

    /**
     * Test that the first response published for a key is the one kept.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testFirstPublishedResponseIsKept(): void
    {
        $store = new IdempotencyStore;

        $store->publish('scope', $this->response('first'));
        $store->publish('scope', $this->response('second'));

        self::assertSame('first', $store->find('scope')?->replay()->getContent());
    }

    /**
     * Test that a response the store fails to keep throws.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testResponseTheStoreFailsToKeepThrows(): void
    {
        assert($this->app !== null);

        FaultyCacheStore::refusingWrites($this->app, 'unwritable');

        Config::set('api-toolkit.idempotency.store', 'unwritable');

        $this->expectException(IdempotencyStoreException::class);
        $this->expectExceptionMessage('The response to an idempotent request could not be stored.');

        (new IdempotencyStore)->publish('scope', $this->response('first'));
    }

    /**
     * Test that the lock on a key is held under the prefixed key for the lock
     * timeout.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testLockIsHeldForTheLockTimeout(): void
    {
        self::assertTrue((new IdempotencyStore)->lock('scope')->get());
        self::assertFalse(Cache::lock('test-prefix:idempotency-lock:scope')->get());
        self::assertTrue((new IdempotencyStore)->lock('other')->get());

        $this->travel(4)->seconds();

        self::assertFalse((new IdempotencyStore)->lock('scope')->get());

        $this->travel(2)->seconds();

        self::assertTrue((new IdempotencyStore)->lock('scope')->get());
    }

    /**
     * Test that a named store keeps the responses in place of the default.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testNamedStoreKeepsTheResponses(): void
    {
        Config::set('api-toolkit.idempotency.store', 'file');

        (new IdempotencyStore)->publish('scope', $this->response('first'));

        self::assertTrue(Cache::store('file')->has('test-prefix:idempotent-response:scope'));
        self::assertFalse(Cache::has('test-prefix:idempotent-response:scope'));
    }

    /**
     * Test that a store without atomic locks is refused, naming it.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testStoreWithoutLocksIsRefused(): void
    {
        $this->useUnreachableCacheStore();

        $this->expectRefusal('unreachable');

        (new IdempotencyStore)->find('scope');
    }

    /**
     * Test that a store that keeps nothing, whose locks always succeed, is
     * refused, naming it.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testStoreKeepingNothingIsRefused(): void
    {
        Config::set('cache.stores.none', ['driver' => 'null']);
        Config::set('api-toolkit.idempotency.store', 'none');

        $this->expectRefusal('none');

        (new IdempotencyStore)->lock('scope');
    }

    /**
     * Expect the store to be refused as one without atomic locks.
     *
     * @param  string  $store
     * @return void
     */
    private function expectRefusal(string $store): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(sprintf('The api-toolkit.idempotency.store setting must be a cache store with atomic locks; [\'%s\'] given.', $store));
    }

    /**
     * Capture a response with the given body.
     *
     * @param  string  $content
     * @return \SineMacula\ApiToolkit\Http\Idempotency\StoredResponse
     */
    private function response(string $content): StoredResponse
    {
        $response = StoredResponse::capture(new Response($content, 201), 'fingerprint', []);

        self::assertNotNull($response);

        return $response;
    }
}
