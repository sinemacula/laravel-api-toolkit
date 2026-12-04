<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Config\VersioningSettings;

/**
 * Tracks the API version in effect: the innermost version set with using(),
 * else the version negotiated for the current request.
 *
 * The negotiated version is read from the request on every call, so one
 * request's version never outlives it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class CurrentApiVersion
{
    /** @var list<\SineMacula\ApiToolkit\Versioning\ApiVersion|null> The versions set with using(), innermost last */
    private array $overrides = [];

    /**
     * Return the version in effect, failing when there is none.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion
     *
     * @throws \LogicException
     */
    public function get(): ApiVersion
    {
        return $this->find()
            ?? throw new \LogicException('No API version is in effect; set one with ApiVersion::using().');
    }

    /**
     * Return the version in effect, if any.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion|null
     */
    public function find(): ?ApiVersion
    {
        if ($this->overrides !== []) {
            return $this->overrides[array_key_last($this->overrides)];
        }

        $container = Container::getInstance();
        $request   = $container->bound('request') ? $container->make('request') : null;
        $version   = $request instanceof Request ? $request->attributes->get(ApiVersion::class) : null;

        return $version instanceof ApiVersion ? $version : null;
    }

    /**
     * Run the callback with the given published version in effect, staged and
     * retired ones included, or with none for null.
     *
     * @template TResult
     *
     * @param  string|null  $date
     * @param  \Closure(): TResult  $callback
     * @return TResult
     *
     * @throws \InvalidArgumentException
     */
    public function using(?string $date, \Closure $callback): mixed
    {
        $this->overrides[] = $date === null ? null : VersioningSettings::registry()->get($date);

        try {
            return $callback();
        } finally {
            array_pop($this->overrides);
        }
    }
}
