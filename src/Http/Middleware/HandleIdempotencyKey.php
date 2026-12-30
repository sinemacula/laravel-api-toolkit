<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Middleware;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Exceptions\FailureReporter;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore;
use SineMacula\ApiToolkit\Http\Idempotency\RequestFingerprint;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * Make the writes that send an Idempotency-Key safe to retry: the first request
 * with a key runs and its response is kept, and a retry with the same key and
 * request is answered with that response without running again.
 *
 * Other methods pass, so it can guard a whole resource route group.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class HandleIdempotencyKey
{
    /** The methods whose requests may send an Idempotency-Key */
    public const array METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** The parameter refusing a request that sends no key */
    public const string REQUIRED = 'required';

    /** The refusal naming the route that passes an unknown parameter */
    private const string UNKNOWN_PARAMETER = 'The idempotency middleware on the [%s] route accepts only the [required] parameter, [%s] given';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver  $middleware
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyStore  $store
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyScope  $scope
     */
    public function __construct(

        /** The resolver reading the route's middleware as the router resolves it. */
        private RouteMiddlewareResolver $middleware,

        /** The store keeping the responses and the locks on their keys. */
        private IdempotencyStore $store,

        /** The scope keeping each caller's keys apart. */
        private IdempotencyScope $scope,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next
     * @param  string  ...$parameters
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyStoreException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException
     */
    public function handle(Request $request, \Closure $next, string ...$parameters): Response
    {
        $key = $this->keyOf($request, $parameters);

        if ($key === null) {
            return $next($request);
        }

        $scope       = $this->scope->of($request, $key);
        $fingerprint = RequestFingerprint::of($request);
        $lock        = $this->store->acquire($scope);

        if ($lock === null) {
            return $this->replay($this->store->find($scope) ?? throw new IdempotencyKeyInUseException, $fingerprint);
        }

        try {
            $stored = $this->store->find($scope);

            return $stored === null ? $this->run($request, $next, $scope, $fingerprint) : $this->replay($stored, $fingerprint);
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Read the key the request is handled under, or null when it passes.
     *
     * A precognitive request runs no action, so it passes, as does a request
     * through a later occurrence of the middleware on its route.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  array<array-key, string>  $parameters
     * @return \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey|null
     *
     * @throws \InvalidArgumentException
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    private function keyOf(Request $request, array $parameters): ?IdempotencyKey
    {
        if (!in_array($request->getMethod(), self::METHODS, true) || $request->isPrecognitive() || $request->attributes->has(self::class)) {
            return null;
        }

        $request->attributes->set(self::class, true);

        $required = $this->isRequired($request, $parameters);
        $key      = IdempotencyKey::fromRequest($request);

        if ($key === null && $required) {
            throw new IdempotencyKeyRequiredException;
        }

        return $key;
    }

    /**
     * Determine whether any occurrence of the middleware on the route requires
     * a key, refusing a parameter it does not accept.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  array<array-key, string>  $parameters
     * @return bool
     *
     * @throws \InvalidArgumentException
     */
    private function isRequired(Request $request, array $parameters): bool
    {
        $route       = $request->route();
        $occurrences = $route instanceof Route ? $this->middleware->idempotencyParameters($route) : [];
        $given       = array_merge(...($occurrences === [] ? [$parameters] : $occurrences));
        $unknown     = array_diff($given, [self::REQUIRED]);

        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(self::UNKNOWN_PARAMETER, $route instanceof Route ? $route->uri() : $request->path(), implode(', ', $unknown)));
        }

        return in_array(self::REQUIRED, $given, true);
    }

    /**
     * Run the request and keep its response for the retries.
     *
     * A response that cannot be kept is still returned, as the action has run.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next
     * @param  string  $scope
     * @param  string  $fingerprint
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private function run(Request $request, \Closure $next, string $scope, string $fingerprint): Response
    {
        $headers  = HttpSettings::idempotencyReplayedHeaders();
        $response = $next($request);
        $stored   = StoredResponse::capture($response, $fingerprint, $headers);

        if ($stored === null) {
            return $response;
        }

        try {
            $this->store->publish($scope, $stored);
        } catch (\Throwable $exception) {
            FailureReporter::report($exception, 'The response to an idempotent request could not be stored.');
        }

        return $response;
    }

    /**
     * Replay the kept response to a retry of the same request.
     *
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\StoredResponse  $stored
     * @param  string  $fingerprint
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException
     */
    private function replay(StoredResponse $stored, string $fingerprint): Response
    {
        if ($stored->fingerprint !== $fingerprint) {
            throw new IdempotencyKeyReusedException;
        }

        return $stored->replay();
    }

    /**
     * Release the lock on the key, reporting a failure instead of throwing it.
     *
     * @param  \Illuminate\Contracts\Cache\Lock  $lock
     * @return void
     */
    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (\Throwable $exception) {
            FailureReporter::report($exception, 'The lock on an idempotency key could not be released.');
        }
    }
}
