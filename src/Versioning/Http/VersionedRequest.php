<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * A request being upgraded from an older API version, before anything parses or
 * validates it.
 *
 * The decoded JSON or form body and the query parameters are rewritten in
 * place; uploaded files and the raw body stay as sent, and a missing key stays
 * distinct from a null one.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class VersionedRequest
{
    /** @var \Symfony\Component\HttpFoundation\InputBag<string> The decoded body of the request */
    private InputBag $body;

    /** @var array<string, mixed> The body as the client sent it */
    private array $originalBody;

    /** @var array<string, mixed> The query parameters as the client sent them */
    private array $originalQuery;

    /**
     * Constructor.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function __construct(

        /** The request being upgraded */
        private Request $request,
    ) {
        $this->body          = $request->isJson() ? $request->json() : $request->request;
        $this->originalBody  = $this->body->all();
        $this->originalQuery = $request->query->all();
    }

    /**
     * Return the query parameters the client sent, before any upgrade.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>
     */
    public static function clientQuery(Request $request): array
    {
        $upgraded = $request->attributes->get(self::class);

        return $upgraded instanceof self ? $upgraded->originalQuery() : $request->query->all();
    }

    /**
     * Determine whether the body holds the given dot path, null or not.
     *
     * @param  string  $path
     * @return bool
     */
    public function has(string $path): bool
    {
        return Arr::has($this->body->all(), $path);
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
        return Arr::get($this->body->all(), $path, $default);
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
        $body = $this->body->all();

        Arr::set($body, $path, $value);

        $this->body->replace($body);
    }

    /**
     * Remove the body value at the given dot path.
     *
     * @param  string  $path
     * @return void
     */
    public function remove(string $path): void
    {
        $body = $this->body->all();

        Arr::forget($body, $path);

        $this->body->replace($body);
    }

    /**
     * Move the body value at one dot path to another, refusing a move onto a
     * path the body already holds.
     *
     * @param  string  $from
     * @param  string  $to
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    public function rename(string $from, string $to): void
    {
        if (!$this->has($from)) {
            return;
        }

        if ($this->has($to)) {
            throw UpgradeRejectedException::collision($to, $to, $from);
        }

        $value = $this->get($from);

        $this->remove($from);
        $this->set($to, $value);
    }

    /**
     * Return the whole body.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return $this->body->all();
    }

    /**
     * Replace the whole body.
     *
     * @param  array<string, mixed>  $body
     * @return void
     */
    public function replaceBody(array $body): void
    {
        $this->body->replace($body);
    }

    /**
     * Return the query parameters, read and written as the parser reads them.
     *
     * @return \SineMacula\ApiToolkit\Versioning\Http\VersionedQuery
     */
    public function query(): VersionedQuery
    {
        return new VersionedQuery($this->request);
    }

    /**
     * Return the body as the client sent it, before any upgrade.
     *
     * @return array<string, mixed>
     */
    public function originalBody(): array
    {
        return $this->originalBody;
    }

    /**
     * Return the query parameters as the client sent them, before any upgrade.
     *
     * @return array<string, mixed>
     */
    public function originalQuery(): array
    {
        return $this->originalQuery;
    }

    /**
     * Refuse the request, naming the input at the given path in the terms of
     * the version the client requested.
     *
     * The path and message reach the client as given.
     *
     * @param  string  $path
     * @param  string  $message
     * @return never
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    public function reject(string $path, string $message): never
    {
        throw UpgradeRejectedException::withMessages([$path => $message]);
    }
}
