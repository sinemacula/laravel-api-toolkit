<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Http;

use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * An error being downgraded to an older API version, read and written through
 * the error envelope of its response.
 *
 * A validation error's meta maps each field to its messages.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class VersionedError
{
    /** @var string The body key the error envelope sits under */
    private const string ENVELOPE = 'error';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse  $response
     */
    public function __construct(

        /** The response carrying the error */
        private VersionedResponse $response,
    ) {}

    /**
     * Return the status code.
     *
     * @return int
     */
    public function status(): int
    {
        return $this->response->status();
    }

    /**
     * Set the status code of the response and of its envelope.
     *
     * @param  int  $status
     * @return void
     */
    public function setStatus(int $status): void
    {
        $this->response->setStatus($status);

        $this->write('status', $status);
    }

    /**
     * Return the headers, read and written in place.
     *
     * @return \Symfony\Component\HttpFoundation\ResponseHeaderBag
     */
    public function headers(): ResponseHeaderBag
    {
        return $this->response->headers();
    }

    /**
     * Return the error code.
     *
     * @return int|string|null
     */
    public function code(): int|string|null
    {
        $code = $this->read('code');

        return is_int($code) || is_string($code) ? $code : null;
    }

    /**
     * Set the error code.
     *
     * @param  int|string  $code
     * @return void
     */
    public function setCode(int|string $code): void
    {
        $this->write('code', $code);
    }

    /**
     * Return the title, if any.
     *
     * @return string|null
     */
    public function title(): ?string
    {
        $title = $this->read('title');

        return is_string($title) ? $title : null;
    }

    /**
     * Set the title, or remove it for null.
     *
     * @param  string|null  $title
     * @return void
     */
    public function setTitle(?string $title): void
    {
        $this->write('title', $title);
    }

    /**
     * Return the detail, if any.
     *
     * @return string|null
     */
    public function detail(): ?string
    {
        $detail = $this->read('detail');

        return is_string($detail) ? $detail : null;
    }

    /**
     * Set the detail, or remove it for null.
     *
     * @param  string|null  $detail
     * @return void
     */
    public function setDetail(?string $detail): void
    {
        $this->write('detail', $detail);
    }

    /**
     * Return the meta.
     *
     * @return array<array-key, mixed>
     */
    public function meta(): array
    {
        $meta = $this->read('meta');

        return is_array($meta) || is_object($meta) ? (array) $meta : [];
    }

    /**
     * Set the meta, or remove it when empty.
     *
     * @param  array<array-key, mixed>  $meta
     * @return void
     */
    public function setMeta(array $meta): void
    {
        $this->write('meta', $meta === [] ? null : (object) $meta);
    }

    /**
     * Read the given key of the envelope.
     *
     * @param  string  $key
     * @return mixed
     */
    private function read(string $key): mixed
    {
        $envelope = $this->response->get(self::ENVELOPE);

        return is_array($envelope) ? $envelope[$key] ?? null : null;
    }

    /**
     * Write the given key of the envelope, or remove it for null.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    private function write(string $key, mixed $value): void
    {
        $envelope = $this->response->get(self::ENVELOPE);
        $envelope = is_array($envelope) ? $envelope : [];

        $this->response->set(self::ENVELOPE, $value === null ? Arr::except($envelope, [$key]) : array_replace($envelope, [$key => $value]));
    }
}
