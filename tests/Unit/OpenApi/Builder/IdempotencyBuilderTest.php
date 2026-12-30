<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyInUseException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyRequiredException;
use SineMacula\ApiToolkit\Exceptions\IdempotencyKeyReusedException;
use SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\OpenApi\Builder\IdempotencyBuilder;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;
use Tests\TestCase;

/**
 * Tests for the IdempotencyBuilder class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(IdempotencyBuilder::class)]
final class IdempotencyBuilderTest extends TestCase
{
    /** The refusals of a write accepting a key */
    private const array EXCEPTIONS = [
        InvalidIdempotencyKeyException::class,
        IdempotencyKeyInUseException::class,
        IdempotencyKeyReusedException::class,
        ServiceUnavailableException::class,
    ];

    /**
     * Test that only a write on a route behind the middleware accepts a key.
     *
     * @return void
     */
    public function testOnlyAWriteBehindTheMiddlewareAcceptsAKey(): void
    {
        self::assertTrue($this->builder()->accepts($this->route('idempotent'), true));
        self::assertFalse($this->builder()->accepts($this->route('idempotent'), false));
        self::assertFalse($this->builder()->accepts($this->route(), true));
    }

    /**
     * Test that a write accepting a key documents its refusals, the missing key
     * first where a key is required, and any other documents none.
     *
     * @return void
     */
    public function testWriteAcceptingAKeyDocumentsItsRefusals(): void
    {
        self::assertSame(self::EXCEPTIONS, $this->builder()->exceptions($this->route('idempotent'), true));
        self::assertSame([IdempotencyKeyRequiredException::class, ...self::EXCEPTIONS], $this->builder()->exceptions($this->route('idempotent:required'), true));
        self::assertSame([], $this->builder()->exceptions($this->route('idempotent:required'), false));
    }

    /**
     * Test that a write accepting a key documents its header, required where a
     * key is required, and any other documents none.
     *
     * @return void
     */
    public function testWriteAcceptingAKeyDocumentsItsHeader(): void
    {
        self::assertSame([$this->parameter(false)], $this->builder()->parameters($this->route('idempotent'), true));
        self::assertSame([$this->parameter(true)], $this->builder()->parameters($this->route('idempotent:required'), true));
        self::assertSame([], $this->builder()->parameters($this->route('idempotent'), false));
    }

    /**
     * Test that the success responses of a write accepting a key document the
     * replay header, and those of any other write do not.
     *
     * @return void
     */
    public function testSuccessResponsesOfAWriteAcceptingAKeyDocumentTheReplayHeader(): void
    {
        self::assertSame([
            'Idempotent-Replayed' => [
                'description' => 'True when the response is the one kept for an earlier request with the same Idempotency-Key, replayed without running again.',
                'schema'      => ['type' => 'string', 'enum' => ['true']],
            ],
        ], $this->builder()->successHeaders(true));
        self::assertSame([], $this->builder()->successHeaders(false));
    }

    /**
     * Build the Idempotency-Key header parameter.
     *
     * @param  bool  $required
     * @return array<string, mixed>
     */
    private function parameter(bool $required): array
    {
        return [
            'name'        => 'Idempotency-Key',
            'in'          => 'header',
            'description' => 'A unique key making the request safe to retry. A retry with the same key and request is answered with the first response, without running again.',
            'required'    => $required,
            'schema'      => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'pattern' => '^[ -~]+$'],
            'example'     => '123e4567-e89b-42d3-a456-426614174000',
        ];
    }

    /**
     * Build a builder reading the application router.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\IdempotencyBuilder
     */
    private function builder(): IdempotencyBuilder
    {
        return new IdempotencyBuilder(new RouteMiddlewareResolver($this->router()));
    }

    /**
     * Register a write route carrying the given middleware.
     *
     * @param  string  ...$middleware
     * @return \Illuminate\Routing\Route
     */
    private function route(string ...$middleware): Route
    {
        return $this->router()->post('documents', static fn (): null => null)->middleware($middleware);
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
