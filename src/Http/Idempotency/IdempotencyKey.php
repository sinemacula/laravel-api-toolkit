<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException;

/**
 * The key a client sends to make a write safe to retry.
 *
 * The key is taken verbatim, so a quoted key keeps its quotes, and values a
 * server joined into one line are one key.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class IdempotencyKey
{
    /** The header the key is read from */
    public const string HEADER = 'Idempotency-Key';

    /** The pattern of a key: 1 to 255 printable ASCII characters */
    private const string PATTERN = '/\A[\x20-\x7E]{1,255}\z/';

    /**
     * Constructor.
     *
     * @param  string  $value
     */
    private function __construct(

        /** The key as the client sent it. */
        public string $value,
    ) {}

    /**
     * Read the request's Idempotency-Key header, or null when it sends none.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return self|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public static function fromRequest(Request $request): ?self
    {
        $values = $request->headers->all(self::HEADER);

        if ($values === []) {
            return null;
        }

        if (count($values) !== 1 || preg_match(self::PATTERN, (string) $values[0]) !== 1) {
            throw new InvalidIdempotencyKeyException;
        }

        return new self((string) $values[0]);
    }
}
