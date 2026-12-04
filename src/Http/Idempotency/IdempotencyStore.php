<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Config\ToolkitConfig;
use SineMacula\ApiToolkit\Enums\CacheKeys;
use SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * Keeps the responses to idempotent requests, and the locks held on their keys
 * while they run, in the configured cache store.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyStore
{
    /**
     * Find the response kept for the scoped key, or null when there is none.
     *
     * @param  string  $scope
     * @return \SineMacula\ApiToolkit\Http\Idempotency\StoredResponse|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public function find(string $scope): ?StoredResponse
    {
        /** @var array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string}|null $entry */
        $entry = $this->repository()->get(CacheKeys::IDEMPOTENT_RESPONSE->resolveKey([$scope]));

        return $entry === null ? null : StoredResponse::fromArray($entry);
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

        if (!$repository->add($key, $response->toArray(), HttpSettings::idempotencyTtl()) && !$repository->has($key)) {
            throw new IdempotencyStoreException('The response to an idempotent request could not be stored.');
        }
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
