<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Support;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Idempotency\Contracts\ResolvesIdempotencyContext;

/**
 * Stub idempotency context resolver answering with a closure, which may break
 * the contract so the scope's refusal can be exercised.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ClosureIdempotencyContext implements ResolvesIdempotencyContext
{
    /**
     * Create a new closure idempotency context resolver.
     *
     * @param  \Closure(\Illuminate\Http\Request): array<array-key, mixed>  $resolve
     * @return void
     */
    public function __construct(

        /** Resolves the context of a request. */
        private \Closure $resolve,
    ) {}

    /**
     * Return the context the closure resolves for the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return list<int|string|null>
     */
    #[\Override]
    public function resolve(Request $request): array
    {
        return ($this->resolve)($request); // @phpstan-ignore return.type
    }
}
