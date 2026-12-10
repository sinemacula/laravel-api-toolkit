<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Metadata;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;

/**
 * Tests for the ErrorDescriptor value object.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ErrorDescriptor::class)]
final class ErrorDescriptorTest extends TestCase
{
    /**
     * Test that all constructor properties are stored and accessible.
     *
     * @return void
     */
    public function testStoresAllProperties(): void
    {
        $descriptor = new ErrorDescriptor(
            code      : 10103,
            httpStatus: 404,
            title     : 'Not Found',
            detail    : 'The requested resource could not be found',
            source    : 'App\Account\Exceptions\Missing',
        );

        self::assertSame(10103, $descriptor->code);
        self::assertSame(404, $descriptor->httpStatus);
        self::assertSame('Not Found', $descriptor->title);
        self::assertSame('The requested resource could not be found', $descriptor->detail);
        self::assertSame('App\Account\Exceptions\Missing', $descriptor->source);
    }

    /**
     * Test that the owning source class defaults to null when omitted.
     *
     * @return void
     */
    public function testSourceDefaultsToNull(): void
    {
        $descriptor = new ErrorDescriptor(
            code      : 10103,
            httpStatus: 404,
            title     : 'Not Found',
            detail    : 'The requested resource could not be found',
        );

        self::assertNull($descriptor->source);
    }

    /**
     * Test that a null title is stored.
     *
     * @return void
     */
    public function testStoresNullTitle(): void
    {
        $descriptor = new ErrorDescriptor(
            code      : 10113,
            httpStatus: 500,
            title     : null,
            detail    : 'The request could not be completed',
        );

        self::assertNull($descriptor->title);
        self::assertSame(10113, $descriptor->code);
    }

    /**
     * Test that the name is the title, else one derived from the code.
     *
     * @return void
     */
    public function testNameIsTheTitleElseDerivedFromTheCode(): void
    {
        $titled   = new ErrorDescriptor(code: 10103, httpStatus: 404, title: 'Not Found', detail: 'Missing');
        $untitled = new ErrorDescriptor(code: 10113, httpStatus: 500, title: null, detail: 'Failed');

        self::assertSame('Not Found', $titled->name());
        self::assertSame('Error 10113', $untitled->name());
    }
}
