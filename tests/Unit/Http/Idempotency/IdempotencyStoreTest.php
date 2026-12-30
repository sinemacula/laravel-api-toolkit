<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use Tests\Concerns\UsesEncryptionKeys;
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
    use UsesEncryptionKeys;

    /** The cache key the response for the scope is kept under */
    private const string KEY = 'test-prefix:idempotent-response:scope';

    /** The message of a kept response that cannot be read back */
    private const string UNREADABLE = 'The response kept for an idempotency key could not be read.';

    /**
     * Set up a known cache prefix, lifetimes and encryption key.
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

        $this->useEncryptionKey('a');
    }

    /**
     * Test that a key nothing was kept for finds nothing.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testKeyWithoutAResponseFindsNothing(): void
    {
        self::assertNull((new IdempotencyStore)->find('scope'));
    }

    /**
     * Provide whether the responses are kept encrypted.
     *
     * @return iterable<string, array{bool}>
     */
    public static function encryptionProvider(): iterable
    {
        yield 'plain' => [false];
        yield 'encrypted' => [true];
    }

    /**
     * Test that a published response is kept until its lifetime ends.
     *
     * @param  bool  $encrypt
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('encryptionProvider')]
    public function testPublishedResponseIsKeptForItsLifetime(bool $encrypt): void
    {
        Config::set('api-toolkit.idempotency.encrypt', $encrypt);

        $store    = new IdempotencyStore;
        $response = $this->response('first');

        $store->publish('scope', $response);

        self::assertSame($response->toArray(), $store->find('scope')?->toArray());

        $this->travel(59)->seconds();

        self::assertNotNull($store->find('scope'));

        $this->travel(2)->seconds();

        self::assertNull($store->find('scope'));
    }

    /**
     * Test that a response is kept plain under the prefixed key by default.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testResponseIsKeptPlainByDefault(): void
    {
        $response = $this->response('first');

        (new IdempotencyStore)->publish('scope', $response);

        self::assertSame($response->toArray(), Cache::get(self::KEY));
    }

    /**
     * Test that an encrypted response is kept under the prefixed key with
     * nothing of it readable.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testEncryptedResponseIsKeptUnreadable(): void
    {
        Config::set('api-toolkit.idempotency.encrypt', true);

        $store    = new IdempotencyStore;
        $response = $this->response('sk_live_secret');

        $store->publish('scope', $response);

        $entry = Cache::get(self::KEY);

        self::assertIsString($entry);
        self::assertStringNotContainsString('sk_live_secret', $entry);
        self::assertStringNotContainsString('fingerprint', $entry);
        self::assertSame($response->toArray(), unserialize(Crypt::decryptString($entry), ['allowed_classes' => false]));
        self::assertSame($response->toArray(), $store->find('scope')?->toArray());
    }

    /**
     * Provide the setting a response is kept under, and the setting it is read
     * under.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function settingChangeProvider(): iterable
    {
        yield 'plain, read once encrypting' => [false, true];
        yield 'encrypted, read once not' => [true, false];
    }

    /**
     * Test that an entry is read in the form it was kept, whatever the setting
     * has since become.
     *
     * @param  bool  $kept
     * @param  bool  $read
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('settingChangeProvider')]
    public function testEntryIsReadInTheFormItWasKept(bool $kept, bool $read): void
    {
        $store    = new IdempotencyStore;
        $response = $this->response('first');

        Config::set('api-toolkit.idempotency.encrypt', $kept);

        $store->publish('scope', $response);

        Config::set('api-toolkit.idempotency.encrypt', $read);

        self::assertSame($response->toArray(), $store->find('scope')?->toArray());
    }

    /**
     * Test that an entry encrypted with a key since rotated is read with it as
     * a previous key.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testEntryEncryptedWithAPreviousKeyIsRead(): void
    {
        Config::set('api-toolkit.idempotency.encrypt', true);

        $store    = new IdempotencyStore;
        $response = $this->response('first');

        $store->publish('scope', $response);

        $this->useEncryptionKey('b', 'a');

        self::assertSame($response->toArray(), $store->find('scope')?->toArray());
    }

    /**
     * Provide the application keys an encrypted entry is read under, and the
     * failure that leaves it unread.
     *
     * @return iterable<string, array{string, class-string<\RuntimeException>}>
     */
    public static function unusableKeyProvider(): iterable
    {
        yield 'a key since rotated' => [self::encryptionKey('b'), DecryptException::class];
        yield 'no key' => ['', MissingAppKeyException::class];
    }

    /**
     * Test that an entry no key decrypts throws, carrying the decryption
     * failure.
     *
     * @param  string  $key
     * @param  class-string<\RuntimeException>  $failure
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('unusableKeyProvider')]
    public function testEntryNoKeyDecryptsThrows(string $key, string $failure): void
    {
        Config::set('api-toolkit.idempotency.encrypt', true);

        $store = new IdempotencyStore;

        $store->publish('scope', $this->response('first'));

        Config::set('app.key', $key);

        $this->forgetEncrypter();

        try {
            $store->find('scope');

            self::fail('The undecryptable entry was read.');
        } catch (IdempotencyStoreException $exception) {
            self::assertSame(self::UNREADABLE, $exception->getMessage());
            self::assertInstanceOf($failure, $exception->getPrevious());
        }
    }

    /**
     * Test that a body that is not valid UTF-8 is kept encrypted intact.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testBinaryBodyIsKeptEncryptedIntact(): void
    {
        Config::set('api-toolkit.idempotency.encrypt', true);

        $store = new IdempotencyStore;

        $store->publish('scope', $this->response("\xff\xfe\x00binary"));

        self::assertSame("\xff\xfe\x00binary", $store->find('scope')?->replay()->getContent());
    }

    /**
     * Provide entries that decrypt to no kept response, or not at all.
     *
     * @return iterable<string, array{\Closure(): string}>
     */
    public static function malformedEntryProvider(): iterable
    {
        yield 'a tampered ciphertext' => [static function (): string {
            /** @var array<string, string> $payload */
            $payload = json_decode((string) base64_decode(Crypt::encryptString(serialize([])), true), true);

            return base64_encode((string) json_encode(['value' => base64_encode('tampered')] + $payload));
        }];
        yield 'an unserialised string' => [static fn (): string => Crypt::encryptString('content')];
        yield 'a serialised string' => [static fn (): string => Crypt::encryptString(serialize('content'))];
        yield 'a serialised object' => [static fn (): string => Crypt::encryptString(serialize(new \ArrayObject))];
        yield 'an array missing a value' => [static fn (): string => Crypt::encryptString(serialize(['fingerprint' => 'f', 'status' => 201, 'headers' => []]))];
        yield 'an array in another order' => [
            static fn (): string => Crypt::encryptString(serialize(['status' => 201, 'fingerprint' => 'f', 'headers' => [], 'content' => ''])),
        ];
        yield 'an array with a value of another type' => [
            static fn (): string => Crypt::encryptString(serialize(['fingerprint' => 'f', 'status' => '201', 'headers' => [], 'content' => ''])),
        ];
    }

    /**
     * Test that an entry that does not decrypt to a kept response throws.
     *
     * @param  \Closure(): string  $entry
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('malformedEntryProvider')]
    public function testMalformedEntryThrows(\Closure $entry): void
    {
        Cache::put(self::KEY, $entry());

        $this->expectException(IdempotencyStoreException::class);
        $this->expectExceptionMessage(self::UNREADABLE);

        (new IdempotencyStore)->find('scope');
    }

    /**
     * Test that a decrypted entry restores no object it holds.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testDecryptedEntryRestoresNoObject(): void
    {
        Cache::put(self::KEY, Crypt::encryptString(serialize(['fingerprint' => 'f', 'status' => 201, 'headers' => ['X-Run' => [new \ArrayObject]], 'content' => ''])));

        $header = (new IdempotencyStore)->find('scope')?->toArray()['headers']['X-Run'][0];

        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $header); // @phpstan-ignore staticMethod.impossibleType
    }

    /**
     * Test that the first response published for a key is the one kept.
     *
     * @param  bool  $encrypt
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    #[DataProvider('encryptionProvider')]
    public function testFirstPublishedResponseIsKept(bool $encrypt): void
    {
        Config::set('api-toolkit.idempotency.encrypt', $encrypt);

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
     * Test that a lock the store fails to take is reported and refused as
     * unavailable.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function testLockTheStoreFailsToTakeIsUnavailable(): void
    {
        assert($this->app !== null);

        FaultyCacheStore::failingAcquisitions($this->app, 'faulty');

        Config::set('api-toolkit.idempotency.store', 'faulty');
        Exceptions::fake();

        try {
            (new IdempotencyStore)->acquire('scope');

            self::fail('The lock failure was swallowed.');
        } catch (ServiceUnavailableException $exception) {
            self::assertSame(FaultyCacheStore::LOCK_FAILURE, $exception->getPrevious()?->getMessage());
        }

        Exceptions::assertReported(static fn (\RuntimeException $exception): bool => $exception->getMessage() === FaultyCacheStore::LOCK_FAILURE);
    }

    /**
     * Test that a lock connection that is not configured is not reported as
     * unavailable.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testUnconfiguredLockConnectionIsNotUnavailable(): void
    {
        Config::set('cache.stores.broken', ['driver' => 'redis', 'connection' => 'default', 'lock_connection' => 'missing']);
        Config::set('api-toolkit.idempotency.store', 'broken');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Redis connection [missing] not configured.');

        (new IdempotencyStore)->acquire('scope');
    }

    /**
     * Test that the lock on a key is held under the prefixed key for the lock
     * timeout.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testLockIsHeldForTheLockTimeout(): void
    {
        self::assertNotNull((new IdempotencyStore)->acquire('scope'));
        self::assertFalse(Cache::lock('test-prefix:idempotency-lock:scope')->get());
        self::assertNotNull((new IdempotencyStore)->acquire('other'));

        $this->travel(4)->seconds();

        self::assertNull((new IdempotencyStore)->acquire('scope'));

        $this->travel(2)->seconds();

        self::assertNotNull((new IdempotencyStore)->acquire('scope'));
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
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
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
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function testStoreKeepingNothingIsRefused(): void
    {
        Config::set('cache.stores.none', ['driver' => 'null']);
        Config::set('api-toolkit.idempotency.store', 'none');

        $this->expectRefusal('none');

        (new IdempotencyStore)->acquire('scope');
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
