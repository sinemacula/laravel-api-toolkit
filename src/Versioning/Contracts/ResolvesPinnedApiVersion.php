<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Contracts;

use Illuminate\Http\Request;

/**
 * Resolves the API version a caller is pinned to, used when a request names
 * none.
 *
 * It runs before route middleware, so the caller is identified from the request
 * alone, such as by its API key, not through authentication.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface ResolvesPinnedApiVersion
{
    /**
     * Return the date of the version the caller is pinned to, or null for a
     * caller without one.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    public function resolve(Request $request): ?string;
}
