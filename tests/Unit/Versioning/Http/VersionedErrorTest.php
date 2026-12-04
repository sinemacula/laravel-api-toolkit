<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Http;

use Illuminate\Http\JsonResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;

/**
 * Tests for an error being downgraded to an older API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionedError::class)]
final class VersionedErrorTest extends TestCase
{
    /** @var array<string, mixed> The envelope of a validation error */
    private const array ENVELOPE = ['error' => ['status' => 422, 'code' => 10106, 'title' => 'Invalid Input', 'detail' => 'The input is invalid.']];

    /**
     * Test that the error reads its envelope, its meta as an array.
     *
     * @return void
     */
    public function testErrorReadsItsEnvelope(): void
    {
        $error = $this->error(['error' => [...self::ENVELOPE['error'], 'meta' => (object) ['name' => ['The name is required.']]]], ['Retry-After' => '5']);

        self::assertSame(422, $error->status());
        self::assertSame('5', $error->headers()->get('Retry-After'));
        self::assertSame(10106, $error->code());
        self::assertSame('Invalid Input', $error->title());
        self::assertSame('The input is invalid.', $error->detail());
        self::assertSame(['name' => ['The name is required.']], $error->meta());
    }

    /**
     * Test that writes keep each key in its place, a status reaching the
     * response and the envelope alike.
     *
     * @return void
     */
    public function testWritesKeepEachKeyInPlace(): void
    {
        $versioned = new VersionedResponse(new JsonResponse([], 422), self::ENVELOPE);
        $error     = new VersionedError($versioned);

        $error->setStatus(400);
        $error->setCode('invalid');
        $error->setTitle('Bad Request');
        $error->setDetail('Check the input.');
        $error->setMeta(['full_name' => ['The full name is required.']]);

        $envelope = $versioned->get('error');

        self::assertIsArray($envelope);
        self::assertSame(400, $versioned->status());
        self::assertSame(['status', 'code', 'title', 'detail', 'meta'], array_keys($envelope));
        self::assertSame(400, $envelope['status']);
        self::assertSame(400, $error->status());
        self::assertSame('invalid', $error->code());
        self::assertSame('Bad Request', $error->title());
        self::assertSame('Check the input.', $error->detail());
        self::assertEquals((object) ['full_name' => ['The full name is required.']], $versioned->get('error.meta'));
    }

    /**
     * Test that a null title or detail and an empty meta are left out of the
     * envelope.
     *
     * @return void
     */
    public function testEmptyValuesAreLeftOut(): void
    {
        $versioned = new VersionedResponse(new JsonResponse, ['error' => [...self::ENVELOPE['error'], 'meta' => (object) ['reason' => 'x']]]);
        $error     = new VersionedError($versioned);

        $error->setTitle(null);
        $error->setDetail(null);
        $error->setMeta([]);

        self::assertSame(['status' => 422, 'code' => 10106], $versioned->get('error'));
        self::assertNull($error->title());
        self::assertNull($error->detail());
        self::assertSame([], $error->meta());
    }

    /**
     * Test that a body without the envelope reads as empty and gains one on the
     * first write.
     *
     * @return void
     */
    public function testBodyWithoutTheEnvelopeGainsOne(): void
    {
        $versioned = new VersionedResponse(new JsonResponse, ['message' => 'Gone', 'error' => 'legacy']);
        $error     = new VersionedError($versioned);

        self::assertNull($error->code());
        self::assertNull($error->title());
        self::assertNull($error->detail());
        self::assertSame([], $error->meta());

        $error->setCode(10101);

        self::assertSame(['message' => 'Gone', 'error' => ['code' => 10101]], $versioned->body());
    }

    /**
     * Test that values of the wrong type read as absent.
     *
     * @return void
     */
    public function testValuesOfTheWrongTypeReadAsAbsent(): void
    {
        $error = $this->error(['error' => ['code' => 1.5, 'title' => 1, 'detail' => [], 'meta' => 'none']]);

        self::assertNull($error->code());
        self::assertNull($error->title());
        self::assertNull($error->detail());
        self::assertSame([], $error->meta());
        self::assertSame(['name' => 'Ada'], $this->error(['error' => ['meta' => ['name' => 'Ada']]])->meta());
    }

    /**
     * Build an error over the given body.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return \SineMacula\ApiToolkit\Versioning\Http\VersionedError
     */
    private function error(array $body, array $headers = []): VersionedError
    {
        return new VersionedError(new VersionedResponse(new JsonResponse([], 422, $headers), $body));
    }
}
