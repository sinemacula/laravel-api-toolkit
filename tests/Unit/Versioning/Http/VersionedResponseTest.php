<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Http;

use Illuminate\Http\JsonResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;

/**
 * Tests for a response being downgraded to an older API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionedResponse::class)]
final class VersionedResponseTest extends TestCase
{
    /**
     * Test that the status and headers are read and written on the response.
     *
     * @return void
     */
    public function testStatusAndHeadersAreThoseOfTheResponse(): void
    {
        $response  = new JsonResponse([], 201, ['Location' => '/users/1']);
        $versioned = new VersionedResponse($response, []);

        self::assertSame(201, $versioned->status());
        self::assertSame('/users/1', $versioned->headers()->get('Location'));

        $versioned->setStatus(200);
        $versioned->headers()->remove('Location');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
    }

    /**
     * Test that dot paths read the body, a null value held apart from a missing
     * one.
     *
     * @return void
     */
    public function testDotPathsReadTheBodyKeepingNullApartFromMissing(): void
    {
        $versioned = new VersionedResponse(new JsonResponse, ['meta' => ['total' => 2, 'next' => null]]);

        self::assertTrue($versioned->has('meta.total'));
        self::assertTrue($versioned->has('meta.next'));
        self::assertFalse($versioned->has('meta.count'));
        self::assertSame(2, $versioned->get('meta.total'));
        self::assertNull($versioned->get('meta.next', 'missing'));
        self::assertSame('missing', $versioned->get('meta.count', 'missing'));
    }

    /**
     * Test that dot paths and replacement write the body, leaving the encoded
     * response alone.
     *
     * @return void
     */
    public function testWritesReachTheBodyAlone(): void
    {
        $response  = new JsonResponse(['meta' => ['total' => 2]]);
        $versioned = new VersionedResponse($response, ['meta' => ['total' => 2]]);

        $versioned->set('pagination.total', $versioned->get('meta.total'));
        $versioned->remove('meta');

        self::assertSame(['pagination' => ['total' => 2]], $versioned->body());
        self::assertSame('{"meta":{"total":2}}', $response->getContent());

        $versioned->replaceBody(['data' => []]);

        self::assertSame(['data' => []], $versioned->body());
    }
}
