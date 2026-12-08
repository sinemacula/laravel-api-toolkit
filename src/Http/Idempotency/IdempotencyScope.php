<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Idempotency\Contracts\ResolvesIdempotencyContext;

/**
 * Scopes an idempotency key to the caller that sent it, so two callers sending
 * the same key never share a response.
 *
 * A user is identified by their class and identifier, and a guest by the
 * session their cookie names, else by their IP: a session started for a request
 * without one is new on every retry. What the caller acts as, when a bound
 * ResolvesIdempotencyContext names it, only splits the caller's keys further.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyScope
{
    /** The refusal of a context other than a list of scalars */
    private const string INVALID_CONTEXT = 'The [ResolvesIdempotencyContext] resolver must return a list of strings, integers or nulls.';

    /**
     * Constructor.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     */
    public function __construct(

        /** The container resolving the bound context resolver */
        private Container $container,
    ) {}

    /**
     * Derive the scope of the key sent with the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey  $key
     * @return string
     *
     * @throws \LogicException
     */
    public function of(Request $request, IdempotencyKey $key): string
    {
        $user    = $request->user();
        $session = $request->hasSession() ? $request->session() : null;
        $guest   = $session !== null && $request->cookies->get($session->getName()) === $session->getId() ? $session->getId() : $request->ip();

        $caller = $user instanceof Authenticatable ? [$user::class, $user->getAuthIdentifier()] : [$guest];

        return hash('sha256', serialize([$caller, $this->context($request), $key->value]));
    }

    /**
     * Return what the request acts as, as the bound resolver names it, else
     * nothing.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return list<int|string|null>
     *
     * @throws \LogicException
     */
    private function context(Request $request): array
    {
        if (!$this->container->bound(ResolvesIdempotencyContext::class)) {
            return [];
        }

        $context = $this->container->make(ResolvesIdempotencyContext::class)->resolve($request);

        self::assertScalarList($context);

        return $context;
    }

    /**
     * Refuse a context other than a list of strings, integers or nulls, so no
     * model or nested array reaches the hash.
     *
     * @param  array<array-key, mixed>  $context
     * @return void
     *
     * @throws \LogicException
     */
    private static function assertScalarList(array $context): void
    {
        $scalars = array_filter($context, static fn (mixed $value): bool => $value === null || is_int($value) || is_string($value));

        if (!array_is_list($context) || $scalars !== $context) {
            throw new \LogicException(self::INVALID_CONTEXT);
        }
    }
}
