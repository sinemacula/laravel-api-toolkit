<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Providers\Registrars;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Enums\MiddlewareScope;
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

/**
 * Registers the toolkit middleware.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class MiddlewareRegistrar
{
    /** The route middleware run after Laravel's, in order, wherever a route declares it */
    private const array PRIORITY = [RequireJsonBody::class, RequireIfMatch::class, EnsureActionIsAuthorized::class, HandleIdempotencyKey::class];

    /**
     * Create a new middleware registrar instance.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @return void
     */
    public function __construct(

        /** The service container for resolving the router and kernel */
        private Container $container,
    ) {}

    /**
     * Register any relevant middleware.
     *
     * Most kernel changes copy the kernel's groups and aliases over the
     * router's, so the router's own are restored once all are made.
     *
     * @return void
     */
    public function register(): void
    {
        $router = $this->container->make(Router::class);

        /** @var \Illuminate\Foundation\Http\Kernel $kernel */
        $kernel = $this->container->make(Kernel::class);

        $this->registerRouterMiddleware($router);

        $groups  = $router->getMiddlewareGroups();
        $aliases = $router->getMiddleware();

        if (HttpSettings::shouldRegisterParserMiddleware()) {
            $kernel->pushMiddleware(ParseApiQuery::class);
        }

        $this->registerVersioningMiddleware($kernel);
        $this->registerMaintenanceModeMiddleware($kernel);
        $this->registerJsonPrettyPrintMiddleware($kernel);
        $this->registerThrottleMiddleware($kernel);
        $this->registerMiddlewarePriority($kernel);

        foreach ($groups as $name => $middleware) {
            $router->middlewareGroup($name, $middleware);
        }

        foreach ($aliases as $alias => $middleware) {
            $router->aliasMiddleware($alias, $middleware);
        }
    }

    /**
     * Register the toolkit's route middleware on the router, leaving an
     * idempotent alias the application claims.
     *
     * @param  \Illuminate\Routing\Router  $router
     * @return void
     */
    private function registerRouterMiddleware(Router $router): void
    {
        if (!array_key_exists('idempotent', $router->getMiddleware())) {
            $router->aliasMiddleware('idempotent', HandleIdempotencyKey::class);
        }

        if (HttpSettings::shouldRegisterThrottle()) {
            $router->aliasMiddleware('throttle', $this->getThrottleMiddleware());
        }

        if (!HttpSettings::shouldPrettyPrintJson() || HttpSettings::jsonPrettyPrintScope() !== MiddlewareScope::API) {
            return;
        }

        $router->pushMiddlewareToGroup('api', JsonPrettyPrint::class);
    }

    /**
     * Register the version negotiation middleware immediately before the query
     * parser, or last when the parser is not global.
     *
     * @param  \Illuminate\Foundation\Http\Kernel  $kernel
     * @return void
     */
    private function registerVersioningMiddleware(HttpKernel $kernel): void
    {
        $middleware = $kernel->getGlobalMiddleware();

        if (!VersioningSettings::isEnabled() || in_array(ResolveApiVersion::class, $middleware, true)) {
            return;
        }

        $parser = array_search(ParseApiQuery::class, $middleware, true);

        array_splice($middleware, $parser === false ? count($middleware) : $parser, 0, ResolveApiVersion::class);

        $kernel->setGlobalMiddleware($middleware);
    }

    /**
     * Register the maintenance mode middleware swap.
     *
     * The swap keeps the framework middleware's position after HandleCors, so
     * the 503 still carries CORS headers. Nothing is added if it was removed.
     *
     * @param  \Illuminate\Foundation\Http\Kernel  $kernel
     * @return void
     */
    private function registerMaintenanceModeMiddleware(HttpKernel $kernel): void
    {
        if (!HttpSettings::shouldSwapMaintenanceMode()) {
            return;
        }

        $kernel->setGlobalMiddleware(array_values(array_unique(array_map(
            static fn (string $middleware): string => $middleware === FrameworkMaintenance::class
                ? PreventRequestsDuringMaintenance::class
                : $middleware,
            $kernel->getGlobalMiddleware(),
        ))));
    }

    /**
     * Register the pretty-print middleware globally or on the api group, as
     * configured.
     *
     * @param  \Illuminate\Foundation\Http\Kernel  $kernel
     * @return void
     */
    private function registerJsonPrettyPrintMiddleware(HttpKernel $kernel): void
    {
        if (!HttpSettings::shouldPrettyPrintJson()) {
            return;
        }

        if (HttpSettings::jsonPrettyPrintScope() === MiddlewareScope::API) {
            $kernel->appendMiddlewareToGroup('api', JsonPrettyPrint::class);

            return;
        }

        $kernel->pushMiddleware(JsonPrettyPrint::class);
    }

    /**
     * Register the throttle alias on the kernel, whose own any later change
     * would copy over the router's.
     *
     * @param  \Illuminate\Foundation\Http\Kernel  $kernel
     * @return void
     */
    private function registerThrottleMiddleware(HttpKernel $kernel): void
    {
        if (!HttpSettings::shouldRegisterThrottle()) {
            return;
        }

        $kernel->setMiddlewareAliases([...$kernel->getMiddlewareAliases(), 'throttle' => $this->getThrottleMiddleware()]);
    }

    /**
     * Run the toolkit's route middleware after Laravel's.
     *
     * Running after authentication, throttling, bindings and authorization, a
     * replay never answers a request one of them refuses, and the caller the
     * key is scoped to is known.
     *
     * @param  \Illuminate\Foundation\Http\Kernel  $kernel
     * @return void
     */
    private function registerMiddlewarePriority(HttpKernel $kernel): void
    {
        foreach (self::PRIORITY as $middleware) {
            $kernel->appendToMiddlewarePriority($middleware);
        }
    }

    /**
     * Return the throttle middleware that should be used.
     *
     * @return string
     */
    private function getThrottleMiddleware(): string
    {
        $customClass = HttpSettings::throttleClass();

        if ($customClass !== null) {
            return $customClass;
        }

        $store = Config::get('cache.default');

        return is_string($store) && Config::get('cache.stores.' . $store . '.driver') === 'redis'
            ? ThrottleRequestsWithRedis::class
            : ThrottleRequests::class;
    }
}
