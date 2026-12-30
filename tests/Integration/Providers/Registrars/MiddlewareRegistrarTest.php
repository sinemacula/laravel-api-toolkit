<?php

declare(strict_types = 1);

namespace Tests\Integration\Providers\Registrars;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Routing\Middleware\ThrottleRequests as FrameworkThrottle;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Http\Middleware\EnsureActionIsAuthorized;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use SineMacula\ApiToolkit\Http\Middleware\JsonPrettyPrint;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\Http\Middleware\PreventRequestsDuringMaintenance;
use SineMacula\ApiToolkit\Http\Middleware\RequireIfMatch;
use SineMacula\ApiToolkit\Http\Middleware\RequireJsonBody;
use SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion;
use SineMacula\ApiToolkit\Http\Middleware\ThrottleRequests;
use SineMacula\ApiToolkit\Http\Middleware\ThrottleRequestsWithRedis;
use SineMacula\ApiToolkit\Providers\Registrars\MiddlewareRegistrar;
use Tests\TestCase;

/**
 * Integration tests for the MiddlewareRegistrar.
 *
 * Also pins how the maintenance swap rewrites a seeded global stack, which the
 * provider suite cannot build.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(MiddlewareRegistrar::class)]
final class MiddlewareRegistrarTest extends TestCase
{
    /**
     * Test that the registrar pushes kernel middleware and aliases throttle.
     *
     * @return void
     */
    public function testRegisterBindsMiddlewareSurface(): void
    {
        $app = $this->getApplication();

        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');

        $config->set('api-toolkit.parser.register_middleware', true);

        $app->forgetInstance(HttpKernel::class);
        $app->forgetInstance(Router::class);
        $app->forgetInstance('router');

        (new MiddlewareRegistrar($app))->register();

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel     = $app->make(HttpKernel::class);
        $middleware = $kernel->getGlobalMiddleware();

        self::assertContains(ParseApiQuery::class, $middleware);
        self::assertContains(PreventRequestsDuringMaintenance::class, $middleware);
        self::assertContains(JsonPrettyPrint::class, $middleware);
        self::assertNotContains(ResolveApiVersion::class, $middleware);

        // Without the framework middleware the toolkit's except list is final
        self::assertNotContains(FrameworkMaintenance::class, $middleware);

        /** @var \Illuminate\Routing\Router $router */
        $router = $app->make(Router::class);

        self::assertArrayHasKey('throttle', $router->getMiddleware());
    }

    /**
     * Provide default cache stores, with the throttle middleware each selects.
     *
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function throttleStoreProvider(): iterable
    {
        yield 'redis driver under another name' => ['valkey', 'redis', ThrottleRequestsWithRedis::class];
        yield 'another driver under the redis name' => ['redis', 'array', ThrottleRequests::class];
    }

    /**
     * Test that the throttle alias follows the default cache store's driver,
     * not its name.
     *
     * @param  string  $store
     * @param  string  $driver
     * @param  class-string  $expected
     * @return void
     */
    #[DataProvider('throttleStoreProvider')]
    public function testThrottleAliasFollowsTheDefaultStoreDriver(string $store, string $driver, string $expected): void
    {
        $app = $this->getApplication();

        Config::set('cache.stores.' . $store, ['driver' => $driver]);
        Config::set('cache.default', $store);

        (new MiddlewareRegistrar($app))->register();

        /** @var \Illuminate\Routing\Router $router */
        $router = $app->make(Router::class);

        self::assertSame($expected, $router->getMiddleware()['throttle']);
    }

    /**
     * Provide default cache drivers and configured throttle classes, with the
     * throttle middleware each selects.
     *
     * @return iterable<string, array{string, class-string|null, class-string}>
     */
    public static function throttleSelectionProvider(): iterable
    {
        yield 'redis store' => ['redis', null, ThrottleRequestsWithRedis::class];
        yield 'another store' => ['array', null, ThrottleRequests::class];
        yield 'custom class' => ['array', FrameworkThrottle::class, FrameworkThrottle::class];
    }

    /**
     * Test that a throttled route still resolves to the toolkit's throttle, and
     * the other aliases are kept, once another package changes the kernel's
     * middleware priority.
     *
     * @param  string  $driver
     * @param  class-string|null  $class
     * @param  class-string  $expected
     * @return void
     */
    #[DataProvider('throttleSelectionProvider')]
    public function testThrottleSurvivesALaterKernelPriorityChange(string $driver, ?string $class, string $expected): void
    {
        $app = $this->getApplication();

        Config::set('cache.stores.throttled', ['driver' => $driver]);
        Config::set('cache.default', 'throttled');
        Config::set('api-toolkit.middleware.throttle.class', $class);

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel = $app->make(HttpKernel::class);

        $kernel->setMiddlewareAliases(['throttle' => ValidatePostSize::class, 'reports' => ParseApiQuery::class]);

        (new MiddlewareRegistrar($app))->register();

        $kernel->prependToMiddlewarePriority(TrustProxies::class);

        $router = $app->make(Router::class);
        $route  = $router->get('documents', static fn (): null => null)->middleware(['throttle:60,1', 'reports', 'idempotent']);

        self::assertSame([
            $expected . ':60,1',
            ParseApiQuery::class,
            HandleIdempotencyKey::class,
        ], $router->gatherRouteMiddleware($route));
        self::assertSame(['throttle' => $expected, 'reports' => ParseApiQuery::class], $kernel->getMiddlewareAliases());
    }

    /**
     * Test that a disabled throttle leaves the kernel's alias alone.
     *
     * @return void
     */
    public function testDisabledThrottleLeavesTheKernelAlias(): void
    {
        $app = $this->getApplication();

        Config::set('api-toolkit.middleware.throttle.enabled', false);

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel = $app->make(HttpKernel::class);

        $kernel->setMiddlewareAliases(['throttle' => FrameworkThrottle::class]);

        (new MiddlewareRegistrar($app))->register();

        self::assertSame(['throttle' => FrameworkThrottle::class], $kernel->getMiddlewareAliases());
    }

    /**
     * Test that the idempotency middleware is aliased as idempotent.
     *
     * @return void
     */
    public function testIdempotentAliasIsRegistered(): void
    {
        $app = $this->getApplication();

        (new MiddlewareRegistrar($app))->register();

        self::assertSame(HandleIdempotencyKey::class, $app->make(Router::class)->getMiddleware()['idempotent']);
    }

    /**
     * Test that an application's own idempotent alias is kept.
     *
     * @return void
     */
    public function testExistingIdempotentAliasIsKept(): void
    {
        $app    = $this->getApplication();
        $router = $app->make(Router::class);

        $router->aliasMiddleware('idempotent', ParseApiQuery::class);

        (new MiddlewareRegistrar($app))->register();

        self::assertSame(ParseApiQuery::class, $router->getMiddleware()['idempotent']);
    }

    /**
     * Provide settings that each change the kernel, with the api group the
     * router is left with.
     *
     * @return iterable<string, array{array<string, mixed>, list<class-string>}>
     */
    public static function kernelChangeProvider(): iterable
    {
        yield 'throttle and priority' => [[], [ParseApiQuery::class]];
        yield 'maintenance swap' => [['middleware.maintenance_mode_swap.enabled' => true], [ParseApiQuery::class]];
        yield 'versioning' => [['versioning.enabled' => true], [ParseApiQuery::class]];
        yield 'pretty print globally' => [['middleware.json_pretty_print.enabled' => true], [ParseApiQuery::class]];
        yield 'pretty print on the api group' => [
            ['middleware.json_pretty_print.enabled' => true, 'middleware.json_pretty_print.scope' => 'api'],
            [ParseApiQuery::class, JsonPrettyPrint::class],
        ];
    }

    /**
     * Test that the router's own groups and aliases survive the kernel changes,
     * which sync the kernel's over them.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<class-string>  $expected
     * @return void
     */
    #[DataProvider('kernelChangeProvider')]
    public function testRouterGroupsAndAliasesSurviveTheKernelChanges(array $settings, array $expected): void
    {
        $app    = $this->getApplication();
        $router = $app->make(Router::class);

        Config::set('api-toolkit.middleware.maintenance_mode_swap.enabled', false);
        Config::set('api-toolkit.middleware.json_pretty_print.enabled', false);

        foreach ($settings as $key => $value) {
            Config::set('api-toolkit.' . $key, $value);
        }

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel = $app->make(HttpKernel::class);

        $kernel->setMiddlewareGroups(['api' => []]);

        $router->pushMiddlewareToGroup('api', ParseApiQuery::class);
        $router->aliasMiddleware('auth', ParseApiQuery::class);

        (new MiddlewareRegistrar($app))->register();

        self::assertSame($expected, $router->getMiddlewareGroups()['api']);
        self::assertSame(ParseApiQuery::class, $router->getMiddleware()['auth']);
    }

    /**
     * Test that the toolkit's route middleware runs after authentication,
     * throttling and authorization, in order, wherever a route declares it.
     *
     * @return void
     */
    public function testToolkitRouteMiddlewareRunsAfterLaravels(): void
    {
        $app = $this->getApplication();

        (new MiddlewareRegistrar($app))->register();

        $router = $app->make(Router::class);
        $route  = $router->post('documents', static fn (): null => null)->middleware([
            HandleIdempotencyKey::class,
            EnsureActionIsAuthorized::class,
            RequireIfMatch::class,
            RequireJsonBody::class,
            'can:create-document',
            FrameworkThrottle::class . ':60,1',
            Authenticate::class,
        ]);

        self::assertSame([
            Authenticate::class,
            FrameworkThrottle::class . ':60,1',
            Authorize::class . ':create-document',
            RequireJsonBody::class,
            RequireIfMatch::class,
            EnsureActionIsAuthorized::class,
            HandleIdempotencyKey::class,
        ], $router->gatherRouteMiddleware($route));
    }

    /**
     * Test that the maintenance swap replaces the framework middleware in situ.
     *
     * @return void
     */
    public function testMaintenanceSwapReplacesFrameworkMiddlewareInPlace(): void
    {
        $middleware = $this->registerOver([TrustProxies::class, HandleCors::class, FrameworkMaintenance::class, ValidatePostSize::class]);

        self::assertSame([TrustProxies::class, HandleCors::class, PreventRequestsDuringMaintenance::class, ValidatePostSize::class], array_slice($middleware, 0, 4));
    }

    /**
     * Test that the maintenance swap does not duplicate the toolkit middleware.
     *
     * @return void
     */
    public function testMaintenanceSwapDoesNotDuplicateToolkitMiddleware(): void
    {
        $middleware = $this->registerOver([HandleCors::class, FrameworkMaintenance::class, PreventRequestsDuringMaintenance::class, ValidatePostSize::class]);

        self::assertSame([HandleCors::class, PreventRequestsDuringMaintenance::class, ValidatePostSize::class], array_slice($middleware, 0, 3));
        self::assertNotContains(FrameworkMaintenance::class, $middleware);
        self::assertCount(1, array_keys($middleware, PreventRequestsDuringMaintenance::class, true));
        self::assertTrue(array_is_list($middleware));
    }

    /**
     * Test that the maintenance swap adds nothing if the framework's is absent.
     *
     * An application that removed it has opted out.
     *
     * @return void
     */
    public function testMaintenanceSwapAddsNothingWhenFrameworkMiddlewareIsAbsent(): void
    {
        $middleware = $this->registerOver([TrustProxies::class, HandleCors::class, ValidatePostSize::class]);

        self::assertSame([TrustProxies::class, HandleCors::class, ValidatePostSize::class], array_slice($middleware, 0, 3));
        self::assertNotContains(PreventRequestsDuringMaintenance::class, $middleware);
    }

    /**
     * Test that the maintenance swap leaves a toolkit registration where it is.
     *
     * @return void
     */
    public function testMaintenanceSwapLeavesExistingToolkitMiddlewareInPlace(): void
    {
        $middleware = $this->registerOver([TrustProxies::class, HandleCors::class, PreventRequestsDuringMaintenance::class]);

        self::assertSame([TrustProxies::class, HandleCors::class, PreventRequestsDuringMaintenance::class], array_slice($middleware, 0, 3));
        self::assertCount(1, array_keys($middleware, PreventRequestsDuringMaintenance::class, true));
    }

    /**
     * Test that version negotiation is registered immediately before the query
     * parser, wherever the parser sits, and only once.
     *
     * @return void
     */
    public function testVersioningRegistersImmediatelyBeforeTheParser(): void
    {
        Config::set('api-toolkit.versioning.enabled', true);

        $middleware = $this->registerOver([HandleCors::class, ParseApiQuery::class, ValidatePostSize::class]);

        self::assertSame([HandleCors::class, ResolveApiVersion::class, ParseApiQuery::class, ValidatePostSize::class], array_slice($middleware, 0, 4));

        (new MiddlewareRegistrar($this->getApplication()))->register();

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel = $this->getApplication()->make(HttpKernel::class);

        self::assertCount(1, array_keys($kernel->getGlobalMiddleware(), ResolveApiVersion::class, true));
    }

    /**
     * Test that version negotiation is registered last when the parser is not
     * global.
     *
     * @return void
     */
    public function testVersioningRegistersLastWithoutTheParser(): void
    {
        Config::set('api-toolkit.versioning.enabled', true);
        Config::set('api-toolkit.parser.register_middleware', false);
        Config::set('api-toolkit.middleware.json_pretty_print.enabled', false);

        $middleware = $this->registerOver([HandleCors::class, ValidatePostSize::class]);

        self::assertSame([HandleCors::class, ValidatePostSize::class, ResolveApiVersion::class], $middleware);
    }

    /**
     * Test that a misspelt pretty-print scope fails rather than registering the
     * middleware globally.
     *
     * @return void
     */
    public function testMisspeltPrettyPrintScopeFails(): void
    {
        $app = $this->getApplication();

        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');

        $config->set('api-toolkit.middleware.json_pretty_print.scope', 'API');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The api-toolkit.middleware.json_pretty_print.scope setting must be one of global, api; [\'API\'] given.');

        (new MiddlewareRegistrar($app))->register();
    }

    /**
     * Seed the kernel's global stack, run the registrar, and return the stack.
     *
     * @param  list<class-string>  $global
     * @return array<int, class-string|string>
     */
    private function registerOver(array $global): array
    {
        $app = $this->getApplication();

        /** @var \Orchestra\Testbench\Http\Kernel $kernel */
        $kernel = $app->make(HttpKernel::class);

        $kernel->setGlobalMiddleware($global);

        (new MiddlewareRegistrar($app))->register();

        return $kernel->getGlobalMiddleware();
    }

    /**
     * Get the application instance.
     *
     * @return \Illuminate\Foundation\Application
     */
    private function getApplication(): Application
    {
        assert($this->app !== null);

        return $this->app;
    }
}
