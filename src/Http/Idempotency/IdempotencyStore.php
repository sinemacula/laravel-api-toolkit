<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Cache\NullStore;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\Cache;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Config\ToolkitConfig;
use SineMacula\ApiToolkit\Enums\CacheKeys;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * Keeps the responses to idempotent requests, and the locks held on their keys
 * while they run, in the configured cache store, encrypting the responses with
 * the application's encrypter when idempotency.encrypt is on.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyStore
{
    /** The message of a kept response that cannot be read back */
    private const string UNREADABLE = 'The response kept for an idempotency key could not be read.';

    /** The type of each value of a kept response, in the order it is kept */
    private const array SHAPE = ['fingerprint' => 'string', 'status' => 'int', 'headers' => 'array', 'content' => 'string'];

    /**
     * Find the response kept for the scoped key, or null when there is none.
     *
     * An entry is read in the form it was kept, encrypted or not, so changing
     * the setting never leaves a kept response unread.
     *
     * @param  string  $scope
     * @return \SineMacula\ApiToolkit\Http\Idempotency\StoredResponse|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException
     */
    public function find(string $scope): ?StoredResponse
    {
        /** @var array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string}|string|null $entry */
        $entry = $this->repository()->get(CacheKeys::IDEMPOTENT_RESPONSE->resolveKey([$scope]));

        if ($entry === null) {
            return null;
        }

        return StoredResponse::fromArray(is_string($entry) ? $this->decrypt($entry) : $entry);
    }

    /**
     * Make the lock held on the scoped key while its request runs.
     *
     * @param  string  $scope
     * @return \Illuminate\Contracts\Cache\Lock
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function lock(string $scope): Lock
    {
        $store = $this->repository()->getStore();

        assert($store instanceof LockProvider);

        return $store->lock(CacheKeys::IDEMPOTENCY_LOCK->resolveKey([$scope]), HttpSettings::idempotencyLockTimeout());
    }

    /**
     * Keep the response for the scoped key unless one is kept already, so the
     * first to complete is the one replayed.
     *
     * @param  string  $scope
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\StoredResponse  $response
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException
     */
    public function publish(string $scope, StoredResponse $response): void
    {
        $repository = $this->repository();
        $key        = CacheKeys::IDEMPOTENT_RESPONSE->resolveKey([$scope]);
        $entry      = HttpSettings::shouldEncryptIdempotentResponses()
            ? $this->encrypter()->encryptString(serialize($response->toArray()))
            : $response->toArray();

        if (!$repository->add($key, $entry, HttpSettings::idempotencyTtl()) && !$repository->has($key)) {
            throw new IdempotencyStoreException('The response to an idempotent request could not be stored.');
        }
    }

    /**
     * Decrypt an entry kept encrypted, refusing one that does not decrypt to a
     * kept response.
     *
     * @param  string  $entry
     * @return array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string}
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException
     */
    private function decrypt(string $entry): array
    {
        try {
            $entry = unserialize($this->encrypter()->decryptString($entry), ['allowed_classes' => false]);
        } catch (DecryptException|\ErrorException $exception) { // @phpstan-ignore catch.neverThrown
            // The error handler throws for a plaintext that is not serialised.
            throw new IdempotencyStoreException(self::UNREADABLE, previous: $exception);
        }

        if (!is_array($entry) || array_map(get_debug_type(...), $entry) !== self::SHAPE) {
            throw new IdempotencyStoreException(self::UNREADABLE);
        }

        /** @var array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string} */
        return $entry;
    }

    /**
     * Resolve the application's encrypter.
     *
     * @return \Illuminate\Contracts\Encryption\StringEncrypter
     */
    private function encrypter(): StringEncrypter
    {
        return Container::getInstance()->make(StringEncrypter::class);
    }

    /**
     * Resolve the configured cache store, refusing one that cannot lock.
     *
     * @return \Illuminate\Contracts\Cache\Repository
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private function repository(): Repository
    {
        $name       = HttpSettings::idempotencyStore();
        $repository = Cache::store($name);
        $store      = $repository->getStore();

        if (!$store instanceof LockProvider || $store instanceof NullStore) {
            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('idempotency.store'), 'a cache store with atomic locks', $name ?? Cache::getDefaultDriver());
        }

        return $repository;
    }
}
