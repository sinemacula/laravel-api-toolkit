<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * A response being downgraded to an older API version, before it is encoded.
 *
 * The body is read and written by dot path; the resources it holds stay nodes,
 * so an older change still finds the resources it targets.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class VersionedResponse
{
    /**
     * Constructor.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(

        /** The response whose status and headers are read and written */
        private readonly JsonResponse $response,

        /** The body, its resources held as nodes */
        private array $body,
    ) {}

    /**
     * Return the status code.
     *
     * @return int
     */
    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * Set the status code.
     *
     * @param  int  $status
     * @return void
     */
    public function setStatus(int $status): void
    {
        $this->response->setStatusCode($status);
    }

    /**
     * Return the headers, read and written in place.
     *
     * @return \Symfony\Component\HttpFoundation\ResponseHeaderBag
     */
    public function headers(): ResponseHeaderBag
    {
        return $this->response->headers;
    }

    /**
     * Determine whether the body holds the given dot path, null or not.
     *
     * @param  string  $path
     * @return bool
     */
    public function has(string $path): bool
    {
        return Arr::has($this->body, $path);
    }

    /**
     * Return the body value at the given dot path.
     *
     * @param  string  $path
     * @param  mixed  $default
     * @return mixed
     */
    public function get(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->body, $path, $default);
    }

    /**
     * Set the body value at the given dot path.
     *
     * @param  string  $path
     * @param  mixed  $value
     * @return void
     */
    public function set(string $path, mixed $value): void
    {
        Arr::set($this->body, $path, $value);
    }

    /**
     * Remove the body value at the given dot path.
     *
     * @param  string  $path
     * @return void
     */
    public function remove(string $path): void
    {
        Arr::forget($this->body, $path);
    }

    /**
     * Return the whole body.
     *
     * @return array<array-key, mixed>
     */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * Replace the whole body.
     *
     * @param  array<array-key, mixed>  $body
     * @return void
     */
    public function replaceBody(array $body): void
    {
        $this->body = $body;
    }
}
