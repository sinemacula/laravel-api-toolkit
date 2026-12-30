<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Foundation\Application;

/**
 * A cache store with atomic locks that fails its reads or its locks, or refuses
 * its writes, as a store under pressure or behind a dropped connection would.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class FaultyCacheStore
{
    /** @var string The message a failed read throws. */
    public const string READ_FAILURE = 'The cache could not be read.';

    /** @var string The message a lock that cannot be made or taken throws. */
    public const string LOCK_FAILURE = 'The lock could not be taken.';

    /** @var string The message a failed lock release throws. */
    public const string RELEASE_FAILURE = 'The lock could not be released.';

    /**
     * Register, under the given name, a store whose reads throw.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @return void
     */
    public static function failingReads(Application $app, string $name): void
    {
        $array = new ArrayStore;

        /** @var \Illuminate\Contracts\Cache\LockProvider&\Illuminate\Contracts\Cache\Store&\Mockery\MockInterface $store */
        $store = \Mockery::mock(Store::class, LockProvider::class);

        $store->shouldReceive('getPrefix')->andReturn('');
        $store->shouldReceive('get')->andThrow(new \RuntimeException(self::READ_FAILURE));
        $store->shouldReceive('lock')->andReturnUsing($array->lock(...));

        self::install($app, $name, $store);
    }

    /**
     * Register, under the given name, a store whose locks cannot be made.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @return void
     */
    public static function failingLocks(Application $app, string $name): void
    {
        $store = self::over(new ArrayStore);

        $store->shouldReceive('lock')->andThrow(new \RuntimeException(self::LOCK_FAILURE));

        self::install($app, $name, $store);
    }

    /**
     * Register, under the given name, a store whose locks cannot be taken.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @return void
     */
    public static function failingAcquisitions(Application $app, string $name): void
    {
        $store = self::over(new ArrayStore);
        $lock  = \Mockery::mock(Lock::class);

        $lock->shouldReceive('get')->andThrow(new \RuntimeException(self::LOCK_FAILURE));

        $store->shouldReceive('lock')->andReturn($lock);

        self::install($app, $name, $store);
    }

    /**
     * Register, under the given name, a store refusing every write.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @return void
     */
    public static function refusingWrites(Application $app, string $name): void
    {
        $array = new ArrayStore;
        $store = self::over($array);

        $store->shouldReceive('lock')->andReturnUsing($array->lock(...));
        $store->shouldReceive('put')->andReturnFalse();

        self::install($app, $name, $store);
    }

    /**
     * Register, under the given name, a store whose lock releases throw.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @return void
     */
    public static function failingReleases(Application $app, string $name): void
    {
        $array = new ArrayStore;
        $store = self::over($array);
        $lock  = \Mockery::mock(Lock::class);

        $lock->shouldReceive('get')->andReturnTrue();
        $lock->shouldReceive('release')->andThrow(new \RuntimeException(self::RELEASE_FAILURE));

        $store->shouldReceive('lock')->andReturn($lock);
        $store->shouldReceive('put')->andReturnUsing($array->put(...));

        self::install($app, $name, $store);
    }

    /**
     * Mock a lockable store reading from the given array store.
     *
     * @param  \Illuminate\Cache\ArrayStore  $array
     * @return \Illuminate\Contracts\Cache\LockProvider&\Illuminate\Contracts\Cache\Store&\Mockery\MockInterface
     */
    private static function over(ArrayStore $array): LockProvider&Store
    {
        /** @var \Illuminate\Contracts\Cache\LockProvider&\Illuminate\Contracts\Cache\Store&\Mockery\MockInterface $store */
        $store = \Mockery::mock(Store::class, LockProvider::class);

        $store->shouldReceive('getPrefix')->andReturn('');
        $store->shouldReceive('get')->andReturnUsing($array->get(...));

        return $store;
    }

    /**
     * Register the store under the given name.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  string  $name
     * @param  \Illuminate\Contracts\Cache\Store  $store
     * @return void
     */
    private static function install(Application $app, string $name, Store $store): void
    {
        /** @var \Illuminate\Cache\CacheManager $cache */
        $cache = $app->make('cache');

        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app->make('config');

        $cache->extend($name, fn (): Repository => new Repository($store));

        $config->set('cache.stores.' . $name, ['driver' => $name]);
    }
}
