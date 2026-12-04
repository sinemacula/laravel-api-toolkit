<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException;
use SineMacula\ApiToolkit\Http\Idempotency\IdempotencyKey;
use Tests\TestCase;

/**
 * Tests for the IdempotencyKey class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(IdempotencyKey::class)]
final class IdempotencyKeyTest extends TestCase
{
    /**
     * Test that a request without the header sends no key.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    public function testAbsentHeaderSendsNoKey(): void
    {
        self::assertNull(IdempotencyKey::fromRequest(Request::create('/', 'POST')));
    }

    /**
     * Provide keys taken as sent.
     *
     * @return iterable<string, array{string}>
     */
    public static function validKeyProvider(): iterable
    {
        yield 'a uuid' => ['8e03978e-40d5-43e8-bc93-6894a57f9324'];
        yield 'one character' => ['a'];
        yield '255 characters' => [str_repeat('k', 255)];
        yield 'a quoted key with spaces and punctuation' => ['"order 42: ~retry!"'];
    }

    /**
     * Test that a key of 1 to 255 printable ASCII characters is taken verbatim.
     *
     * @param  string  $value
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    #[DataProvider('validKeyProvider')]
    public function testValidKeyIsTakenVerbatim(string $value): void
    {
        self::assertSame($value, IdempotencyKey::fromRequest($this->request([$value]))?->value);
    }

    /**
     * Provide header lines that are not one valid key.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidKeyProvider(): iterable
    {
        yield 'empty' => [['']];
        yield '256 characters' => [[str_repeat('k', 256)]];
        yield 'a control character' => [["key\t1"]];
        yield 'a non-ASCII character' => [['clé']];
        yield 'a trailing newline' => [["key\n"]];
        yield 'two values' => [['key-1', 'key-2']];
    }

    /**
     * Test that anything but one valid key is refused.
     *
     * @param  list<string>  $lines
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidIdempotencyKeyException
     */
    #[DataProvider('invalidKeyProvider')]
    public function testInvalidKeyIsRefused(array $lines): void
    {
        $this->expectException(InvalidIdempotencyKeyException::class);

        IdempotencyKey::fromRequest($this->request($lines));
    }

    /**
     * Build a write sending the given Idempotency-Key lines.
     *
     * @param  list<string>  $lines
     * @return \Illuminate\Http\Request
     */
    private function request(array $lines): Request
    {
        $request = Request::create('/', 'POST');

        $request->headers->set('Idempotency-Key', $lines);

        return $request;
    }
}
