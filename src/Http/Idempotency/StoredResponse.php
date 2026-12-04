<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use SineMacula\ApiToolkit\Exceptions\InvalidInputException;
use SineMacula\ApiToolkit\Exceptions\LockUnavailableException;
use SineMacula\Http\Enums\HttpHeader;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The response to an idempotent request, kept to answer its retries.
 *
 * Only a success or a client error the action answered is kept. A refusal that
 * means "not now" (401, 403, 419, 429, a failed validation or a held service
 * lock) and a server error are not, so a retry with the same key runs again;
 * nor is a streamed or file response, which cannot be read back. Set-Cookie is
 * never kept.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class StoredResponse
{
    /** The header marking a replayed response */
    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    /** The client errors that refuse the request for now, never for good */
    private const array TRANSIENT_STATUSES = [401, 403, 419, 429];

    /** The exceptions refusing a request a corrected retry can pass */
    private const array TRANSIENT_EXCEPTIONS = [ValidationException::class, InvalidInputException::class, LockUnavailableException::class];

    /**
     * Constructor.
     *
     * @param  string  $fingerprint
     * @param  int  $status
     * @param  array<string, list<string|null>>  $headers
     * @param  string  $content
     */
    private function __construct(

        /** The fingerprint of the request the response answered. */
        public string $fingerprint,

        /** The response status. */
        private int $status,

        /** The response headers kept, by name. */
        private array $headers,

        /** The response body. */
        private string $content,
    ) {}

    /**
     * Capture the response to the request with the given fingerprint, or null
     * when it is not kept.
     *
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @param  string  $fingerprint
     * @param  list<string>  $headers
     * @return self|null
     */
    public static function capture(SymfonyResponse $response, string $fingerprint, array $headers): ?self
    {
        $content = $response->getContent();

        if (!is_string($content) || !self::isKept($response)) {
            return null;
        }

        $kept = [];

        foreach ([HttpHeader::CONTENT_TYPE->getName(), ...$headers] as $name) {

            if (!$response->headers->has($name) || strcasecmp($name, HttpHeader::SET_COOKIE->getName()) === 0) {
                continue;
            }

            $kept[$name] = $response->headers->all($name);
        }

        return new self($fingerprint, $response->getStatusCode(), $kept, $content);
    }

    /**
     * Restore a response kept by toArray().
     *
     * @param  array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string}  $entry
     * @return self
     */
    public static function fromArray(array $entry): self
    {
        return new self($entry['fingerprint'], $entry['status'], $entry['headers'], $entry['content']);
    }

    /**
     * Return the response as scalars a cache store keeps without classes.
     *
     * @return array{fingerprint: string, status: int, headers: array<string, list<string|null>>, content: string}
     */
    public function toArray(): array
    {
        return [
            'fingerprint' => $this->fingerprint,
            'status'      => $this->status,
            'headers'     => $this->headers,
            'content'     => $this->content,
        ];
    }

    /**
     * Build the replay of the response, marked as replayed.
     *
     * @return \Illuminate\Http\Response
     */
    public function replay(): Response
    {
        return new Response($this->content, $this->status, [...$this->headers, self::REPLAYED_HEADER => 'true']);
    }

    /**
     * Determine whether the response is kept to answer retries.
     *
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @return bool
     */
    private static function isKept(SymfonyResponse $response): bool
    {
        $exception = property_exists($response, 'exception') ? $response->exception : null;

        foreach (self::TRANSIENT_EXCEPTIONS as $transient) {
            if ($exception instanceof $transient) {
                return false;
            }
        }

        return ($response->isSuccessful() || $response->isClientError())
            && !in_array($response->getStatusCode(), self::TRANSIENT_STATUSES, true);
    }
}
