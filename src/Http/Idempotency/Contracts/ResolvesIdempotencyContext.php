<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency\Contracts;

use Illuminate\Http\Request;

/**
 * Resolves what a caller acts as beyond who authenticated, such as a principal
 * or an active tenant, so a key sent as one is never replayed to another.
 *
 * It runs after the route's authentication, so it reads the trusted context the
 * action runs under, never unverified input, and names it completely: the same
 * values for every request acting the same way, and different values for any
 * other. Middleware selecting that context must run before the idempotency
 * middleware.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface ResolvesIdempotencyContext
{
    /**
     * Return the values naming what the request acts as, such as the type and
     * identifier of its principal and of its active tenant, or none.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return list<int|string|null>
     */
    public function resolve(Request $request): array;
}
