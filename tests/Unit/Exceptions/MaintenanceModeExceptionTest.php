<?php

declare(strict_types = 1);

namespace Tests\Unit\Exceptions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Exceptions\MaintenanceModeException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;

/**
 * Tests for the MaintenanceModeException.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(MaintenanceModeException::class)]
final class MaintenanceModeExceptionTest extends TestCase
{
    /**
     * Test that the retry is documented in seconds or as an HTTP date, beside
     * the refresh interval.
     *
     * @return void
     */
    public function testRetryIsDocumentedInSecondsOrAsAnHttpDate(): void
    {
        self::assertSame([
            'Retry-After' => [
                'description' => 'The number of seconds to wait, or the HTTP date after which to retry.',
                'schema'      => ['anyOf' => [
                    ['type' => 'integer', 'minimum' => 0],
                    [
                        'type'    => 'string',
                        'pattern' => '^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$',
                    ],
                ]],
            ],
            'Refresh' => ['description' => 'The number of seconds after which the client may reload.', 'schema' => ['type' => 'integer']],
        ], (new ResponseHeaderResolver)->forException(MaintenanceModeException::class));
    }
}
