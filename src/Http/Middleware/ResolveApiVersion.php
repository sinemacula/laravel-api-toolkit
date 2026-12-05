<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Middleware;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException;
use SineMacula\ApiToolkit\Exceptions\NotFoundException;
use SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\ApiVersionRegistry;
use SineMacula\ApiToolkit\Versioning\Contracts\ResolvesPinnedApiVersion;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Negotiate the API version of a request to a route in the versioned group,
 * upgrade the request to the current contract, and describe the version on the
 * response.
 *
 * The route is matched here, before the router does, so CORS preflights,
 * unmatched requests and routes outside the group pass untouched.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ResolveApiVersion
{
    /** @var array<string, string> The headers of a refusal, which no version varies */
    private const array REFUSAL_HEADERS = ['Cache-Control' => 'no-store'];

    /**
     * Constructor.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @param  \Illuminate\Routing\Router  $router
     */
    public function __construct(

        /** The container resolving the pin resolver, changes and exception handler */
        private Container $container,

        /** The router whose routes are matched */
        private Router $router,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $route = $this->negotiatedRoute($request);

        if ($route === null) {
            return $next($request);
        }

        $registry  = VersioningSettings::registry();
        $requested = $request->headers->all(VersioningSettings::header());
        $named     = $requested !== [];
        $version   = $named ? $this->requested($registry, $requested) : $this->assigned($registry, $request);

        $operation = $this->operation($route);

        $request->attributes->set(ApiVersion::class, $version);

        try {
            $changes    = array_map(fn (string $class): VersionChange => $this->container->make($class), $registry->changesAfter($version));
            $downgrader = new Downgrader(array_reverse($changes), $operation);

            $request->attributes->set(Downgrader::class, $downgrader);

            $this->upgrade($request, $registry, $version, $changes, $operation);
        } catch (\Throwable $exception) {
            return $this->describe($this->render($request, $exception), $version, $named);
        }

        $response = $next($request);

        // A resource response the router never prepared is downgraded here
        $downgrader->settle($request, $response);

        return $this->describe($response, $version, $named);
    }

    /**
     * Return the route the request matches when it negotiates a version.
     *
     * The match binds the route's parameters, which the router binds again.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Routing\Route|null
     */
    private function negotiatedRoute(Request $request): ?Route
    {
        if ($request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method')) {
            return null;
        }

        try {
            $route = $this->router->getRoutes()->match($request);
        } catch (MethodNotAllowedHttpException|NotFoundHttpException) {
            return null;
        }

        return $this->isInGroup($route, VersioningSettings::group()) ? $route : null;
    }

    /**
     * Determine whether the route sits in the given middleware group, directly
     * or through a group nesting it, and does not exclude it either way.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  string  $group
     * @return bool
     */
    private function isInGroup(Route $route, string $group): bool
    {
        return isset($this->expand($route->middleware())[$group])
            && !isset($this->expand($route->excludedMiddleware())[$group]);
    }

    /**
     * Expand the middleware names through every group they nest.
     *
     * @param  array<array-key, mixed>  $names
     * @return array<string, true>
     */
    private function expand(array $names): array
    {
        $groups   = $this->router->getMiddlewareGroups();
        $expanded = [];

        while ($names !== []) {

            $name = array_shift($names);

            if (!is_string($name) || isset($expanded[$name])) {
                continue;
            }

            $expanded[$name] = true;
            $names           = [...$names, ...$groups[$name] ?? []];
        }

        return $expanded;
    }

    /**
     * Return the version the request header names, refusing anything but one
     * published, released and unretired version.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry  $registry
     * @param  list<string|null>  $requested
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    private function requested(ApiVersionRegistry $registry, array $requested): ApiVersion
    {
        $version = count($requested) === 1 ? $registry->find((string) $requested[0]) : null;

        if ($version?->retired === true) {
            throw new RetiredApiVersionException(headers: self::REFUSAL_HEADERS);
        }

        if ($version === null || $version->isStaged()) {
            throw new UnsupportedApiVersionException(headers: self::REFUSAL_HEADERS);
        }

        return $version;
    }

    /**
     * Return the version the caller is pinned to, else the fallback, refusing a
     * request with neither.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry  $registry
     * @param  \Illuminate\Http\Request  $request
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     * @throws \LogicException
     */
    private function assigned(ApiVersionRegistry $registry, Request $request): ApiVersion
    {
        $date = $this->container->bound(ResolvesPinnedApiVersion::class)
            ? $this->container->make(ResolvesPinnedApiVersion::class)->resolve($request)
            : null;

        $date ??= VersioningSettings::fallback()
            ?? throw new ApiVersionRequiredException(headers: self::REFUSAL_HEADERS);

        $version = $registry->find($date);

        if ($version?->retired === true) {
            throw new RetiredApiVersionException(headers: self::REFUSAL_HEADERS);
        }

        if ($version === null || $version->isStaged()) {
            throw new \LogicException(sprintf('The API version [%s] assigned to a request is not a released, published version.', $date));
        }

        return $version;
    }

    /**
     * Return the names the route's operation goes by: its route name, if any,
     * and its Controller@action.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return array{string|null, string}
     */
    private function operation(Route $route): array
    {
        return [$route->getName(), ltrim($route->getActionName(), '\\')];
    }

    /**
     * Refuse an operation the version no longer serves, then upgrade the
     * request through every newer change to the operation, oldest first.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry  $registry
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion  $version
     * @param  list<\SineMacula\ApiToolkit\Versioning\VersionChange>  $changes
     * @param  array{string|null, string}  $operation
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\NotFoundException
     */
    private function upgrade(Request $request, ApiVersionRegistry $registry, ApiVersion $version, array $changes, array $operation): void
    {
        foreach ($registry->changesThrough($version) as $change) {
            if (array_intersect($operation, $this->container->make($change)->removesOperations()) !== []) {
                throw new NotFoundException;
            }
        }

        $upgraded = null;

        foreach ($changes as $change) {

            $operations = $change->operations();

            if (!in_array(VersionChange::EVERY_OPERATION, $operations, true) && array_intersect($operation, $operations) === []) {
                continue;
            }

            $upgraded ??= new VersionedRequest($request);

            $change->upgradeRequest($upgraded);
        }

        if ($upgraded === null) {
            return;
        }

        $request->attributes->set(VersionedRequest::class, $upgraded);
    }

    /**
     * Report and render an exception raised before the request reached the rest
     * of the pipeline, as the routing pipeline would.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Throwable  $exception
     * @return \Symfony\Component\HttpFoundation\Response
     */
    private function render(Request $request, \Throwable $exception): Response
    {
        $handler = $this->container->make(ExceptionHandler::class);

        $handler->report($exception);

        $response = $handler->render($request, $exception);

        if (method_exists($response, 'withException')) {
            $response->withException($exception);
        }

        return $response;
    }

    /**
     * Describe the version and its lifecycle on the response.
     *
     * A version the request did not name is invisible to Vary, so no shared
     * cache may store the response.
     *
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion  $version
     * @param  bool  $named
     * @return \Symfony\Component\HttpFoundation\Response
     */
    private function describe(Response $response, ApiVersion $version, bool $named): Response
    {
        $header = VersioningSettings::header();

        $response->headers->set($header, $version->date);
        $response->setVary($header, false);

        if (!$named && ($response->headers->hasCacheControlDirective('public') || $response->headers->getCacheControlDirective('private') !== true)) {
            $response->setPrivate();
        }

        if ($version->deprecatedAt !== null) {
            $response->headers->set('Deprecation', '@' . CarbonImmutable::parse($version->deprecatedAt, 'UTC')->getTimestamp());
        }

        if ($version->sunsetAt !== null) {
            $response->headers->set('Sunset', CarbonImmutable::parse($version->sunsetAt, 'UTC')->toRfc7231String());
        }

        if ($version->deprecatedAt !== null && $version->guide !== null) {
            $response->headers->set('Link', sprintf('<%s>; rel="deprecation"', $version->guide), false);
        }

        return $response;
    }
}
