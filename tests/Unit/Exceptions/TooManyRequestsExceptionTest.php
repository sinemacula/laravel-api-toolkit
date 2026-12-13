<?php

declare(strict_types = 1);

namespace Tests\Unit\Exceptions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Exceptions\TooManyRequestsException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;

/**
 * Tests for the TooManyRequestsException.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TooManyRequestsException::class)]
final class TooManyRequestsExceptionTest extends TestCase
{
    /**
     * Test that the rate limiter headers are documented as non-negative
     * integers.
     *
     * @return void
     */
    public function testRateLimiterHeadersAreDocumentedAsNonNegativeIntegers(): void
    {
        self::assertSame([
            'Retry-After'           => ['description' => 'The number of seconds to wait before retrying.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
            'X-RateLimit-Limit'     => ['description' => 'The number of requests allowed in the current window.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
            'X-RateLimit-Remaining' => ['description' => 'The number of requests left in the current window.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
            'X-RateLimit-Reset'     => ['description' => 'The Unix timestamp at which the current window resets.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
        ], (new ResponseHeaderResolver)->forException(TooManyRequestsException::class));
    }
}
