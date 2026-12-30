<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use Illuminate\Routing\Route;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException;
use SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;

/**
 * Builds what an operation documents of a write accepting an Idempotency-Key:
 * the key's header parameter, its refusals and the replay header.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyBuilder
{
    /** The refusals of a write accepting a key, whether or not it requires one */
    private const array EXCEPTIONS = [
        InvalidIdempotencyKeyException::class,
        IdempotencyKeyInUseException::class,
        IdempotencyKeyReusedException::class,
        ServiceUnavailableException::class,
    ];

    /** The example key, a UUID */
    private const string KEY_EXAMPLE = '123e4567-e89b-42d3-a456-426614174000';

    /** The header marking a replayed response */
    private const array REPLAYED_HEADER = [
        StoredResponse::REPLAYED_HEADER => [
            'description' => 'True when the response is the one kept for an earlier request with the same Idempotency-Key, replayed without running again.',
            'schema'      => ['type' => 'string', 'enum' => ['true']],
        ],
    ];

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver  $middleware
     */
    public function __construct(

        /** The resolver reading whether a route accepts or requires a key. */
        private RouteMiddlewareResolver $middleware,
    ) {}

    /**
     * Determine whether a verb of the route accepts a key: one that writes, on
     * a route behind the middleware.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  bool  $writes
     * @return bool
     */
    public function accepts(Route $route, bool $writes): bool
    {
        return $writes && $this->middleware->acceptsIdempotencyKey($route);
    }

    /**
     * List the exceptions a write accepting a key raises before its action
     * runs.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  bool  $accepts
     * @return list<class-string<\Throwable>>
     */
    public function exceptions(Route $route, bool $accepts): array
    {
        if (!$accepts) {
            return [];
        }

        return $this->middleware->requiresIdempotencyKey($route) ? [IdempotencyKeyRequiredException::class, ...self::EXCEPTIONS] : self::EXCEPTIONS;
    }

    /**
     * Build the header parameter of a write accepting a key, required where its
     * absence is refused.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  bool  $accepts
     * @return list<array<string, mixed>>
     */
    public function parameters(Route $route, bool $accepts): array
    {
        if (!$accepts) {
            return [];
        }

        return [[
            'name'        => IdempotencyKey::HEADER,
            'in'          => 'header',
            'description' => 'A unique key making the request safe to retry. A retry with the same key and request is answered with the first response, without running again.',
            'required'    => $this->middleware->requiresIdempotencyKey($route),
            'schema'      => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'pattern' => '^[ -~]+$'],
            'example'     => self::KEY_EXAMPLE,
        ]];
    }

    /**
     * Build the headers of the success responses of a write accepting a key.
     *
     * @param  bool  $accepts
     * @return array<string, array<string, mixed>>
     */
    public function successHeaders(bool $accepts): array
    {
        return $accepts ? self::REPLAYED_HEADER : [];
    }
}
