<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Scopes an idempotency key to the caller that sent it, so two callers sending
 * the same key never share a response.
 *
 * A user is identified by their class and identifier, and a guest by their
 * session when one is started, else by their IP.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyScope
{
    /**
     * Derive the scope of the key sent with the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey  $key
     * @return string
     */
    public static function of(Request $request, IdempotencyKey $key): string
    {
        $user  = $request->user();
        $guest = $request->hasSession() && $request->session()->isStarted() ? $request->session()->getId() : $request->ip();

        $caller = $user instanceof Authenticatable ? [$user::class, $user->getAuthIdentifier()] : [$guest];

        return hash('sha256', serialize([$caller, $key->value]));
    }
}
