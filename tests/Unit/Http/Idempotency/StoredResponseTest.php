<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\ConflictException;
use SineMacula\ApiToolkit\Exceptions\InvalidInputException;
use SineMacula\ApiToolkit\Exceptions\LockUnavailableException;
use SineMacula\ApiToolkit\Exceptions\QueryTooExpensiveException;
use SineMacula\ApiToolkit\Http\Idempotency\StoredResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Tests for the StoredResponse class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(StoredResponse::class)]
final class StoredResponseTest extends TestCase
{
    /** The fingerprint of the request every response answers */
    private const string FINGERPRINT = 'fingerprint';

    /**
     * Test that a response is kept as scalars: its status, Content-Type, the
     * listed headers it sends and its body, never a Set-Cookie.
     *
     * @return void
     */
    public function testResponseIsKeptAsScalars(): void
    {
        $response = new JsonResponse(['id' => 1], 201, ['Location' => '/documents/1', 'X-Trace' => 'abc', 'Set-Cookie' => 'session=1']);

        $stored = StoredResponse::capture($response, self::FINGERPRINT, ['ETag', 'set-cookie', 'Location']);

        self::assertNotNull($stored);
        self::assertSame([
            'fingerprint' => self::FINGERPRINT,
            'status'      => 201,
            'headers'     => ['Content-Type' => ['application/json'], 'Location' => ['/documents/1']],
            'content'     => '{"id":1}',
        ], $stored->toArray());
    }

    /**
     * Test that the replay answers with the kept response, marked as replayed.
     *
     * @return void
     */
    public function testReplayAnswersWithTheKeptResponse(): void
    {
        $response = new JsonResponse(['id' => 1], 201, ['Location' => '/documents/1', 'X-Trace' => 'abc']);
        $stored   = StoredResponse::capture($response, self::FINGERPRINT, ['Location']);

        self::assertNotNull($stored);

        $replay = StoredResponse::fromArray($stored->toArray())->replay();

        self::assertSame(201, $replay->getStatusCode());
        self::assertSame('{"id":1}', $replay->getContent());
        self::assertSame('application/json', $replay->headers->get('Content-Type'));
        self::assertSame('/documents/1', $replay->headers->get('Location'));
        self::assertSame('true', $replay->headers->get('Idempotent-Replayed'));
        self::assertFalse($replay->headers->has('X-Trace'));
    }

    /**
     * Provide responses that are kept to answer retries.
     *
     * @return iterable<string, array{\Closure(): \Symfony\Component\HttpFoundation\Response}>
     */
    public static function keptResponseProvider(): iterable
    {
        yield 'a 200' => [static fn (): SymfonyResponse => new Response('ok')];
        yield 'a 204' => [static fn (): SymfonyResponse => new Response('', 204)];
        yield 'a 299' => [static fn (): SymfonyResponse => new Response('', 299)];
        yield 'a response with no exception property' => [static fn (): SymfonyResponse => new SymfonyResponse('ok')];
        yield 'a 400' => [static fn (): SymfonyResponse => new Response('', 400)];
        yield 'a 404' => [static fn (): SymfonyResponse => new Response('', 404)];
        yield 'a 409 the action threw' => [static fn (): SymfonyResponse => (new Response('', 409))->withException(new ConflictException)];
        yield 'a 412' => [static fn (): SymfonyResponse => new Response('', 412)];
        yield 'a domain 422' => [static fn (): SymfonyResponse => (new Response('', 422))->withException(new QueryTooExpensiveException)];
        yield 'a 499' => [static fn (): SymfonyResponse => new Response('', 499)];
    }

    /**
     * Test that a success or a client error the action answered is kept.
     *
     * @param  \Closure(): \Symfony\Component\HttpFoundation\Response  $response
     * @return void
     */
    #[DataProvider('keptResponseProvider')]
    public function testSuccessOrClientErrorIsKept(\Closure $response): void
    {
        self::assertNotNull(StoredResponse::capture($response(), self::FINGERPRINT, []));
    }

    /**
     * Provide responses a retry with the same key must run again for, or that
     * cannot be read back.
     *
     * @return iterable<string, array{\Closure(): \Symfony\Component\HttpFoundation\Response}>
     */
    public static function unkeptResponseProvider(): iterable
    {
        yield 'an informational response' => [static fn (): SymfonyResponse => new Response('', 103)];
        yield 'a 199' => [static fn (): SymfonyResponse => new Response('', 199)];
        yield 'a redirect' => [static fn (): SymfonyResponse => new RedirectResponse('/documents/1')];
        yield 'a 399' => [static fn (): SymfonyResponse => new Response('', 399)];
        yield 'a 500' => [static fn (): SymfonyResponse => new Response('', 500)];
        yield 'a 503' => [static fn (): SymfonyResponse => new Response('', 503)];
        yield 'a 401' => [static fn (): SymfonyResponse => new Response('', 401)];
        yield 'a 403' => [static fn (): SymfonyResponse => new Response('', 403)];
        yield 'a 419' => [static fn (): SymfonyResponse => new Response('', 419)];
        yield 'a 429' => [static fn (): SymfonyResponse => new Response('', 429)];
        yield 'a failed validation' => [static fn (): SymfonyResponse => (new Response('', 422))->withException(ValidationException::withMessages(['title' => 'Required.']))];
        yield 'invalid input' => [static fn (): SymfonyResponse => (new Response('', 422))->withException(new InvalidInputException)];
        yield 'a held service lock' => [static fn (): SymfonyResponse => (new Response('', 423))->withException(new LockUnavailableException)];
        yield 'a streamed response' => [static fn (): SymfonyResponse => new StreamedResponse(static function (): void {})];
        yield 'a streamed JSON response' => [static fn (): SymfonyResponse => new StreamedJsonResponse(['id' => 1])];
        yield 'a file' => [static fn (): SymfonyResponse => new BinaryFileResponse(__FILE__)];
    }

    /**
     * Test that a response a retry must run again for, or that cannot be read
     * back, is not kept.
     *
     * @param  \Closure(): \Symfony\Component\HttpFoundation\Response  $response
     * @return void
     */
    #[DataProvider('unkeptResponseProvider')]
    public function testResponseARetryMustRunAgainForIsNotKept(\Closure $response): void
    {
        self::assertNull(StoredResponse::capture($response(), self::FINGERPRINT, []));
    }
}
