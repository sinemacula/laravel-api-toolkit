<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use Illuminate\Container\Container;
use SineMacula\ApiToolkit\Versioning\Enums\ApiVersionStatus;

/**
 * A published API version, named by its date, with its lifecycle.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ApiVersion
{
    /**
     * Constructor.
     *
     * @param  string  $date
     * @param  list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>  $changes
     * @param  string|null  $deprecatedAt
     * @param  string|null  $sunsetAt
     * @param  string|null  $guide
     * @param  bool  $retired
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry  $registry
     */
    public function __construct(

        /** The Y-m-d date naming the version */
        public string $date,

        /** The changes the version introduces, in the order they apply */
        public array $changes,

        /** The date the version is deprecated from, if any */
        public ?string $deprecatedAt,

        /** The date the version stops being served, if any */
        public ?string $sunsetAt,

        /** The URL of the guide to migrating off the version, if any */
        public ?string $guide,

        /** Whether the version is no longer served */
        public bool $retired,

        /** The registry the version is published in */
        private ApiVersionRegistry $registry,
    ) {}

    /**
     * Return the version in effect, failing when there is none.
     *
     * @return self
     */
    public static function current(): self
    {
        return Container::getInstance()->make(CurrentApiVersion::class)->get();
    }

    /**
     * Return the version in effect, if any.
     *
     * @return self|null
     */
    public static function find(): ?self
    {
        return Container::getInstance()->make(CurrentApiVersion::class)->find();
    }

    /**
     * Run the callback with the given version in effect, or none for null.
     *
     * @template TResult
     *
     * @param  string|null  $date
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    public static function using(?string $date, \Closure $callback): mixed
    {
        return Container::getInstance()->make(CurrentApiVersion::class)->using($date, $callback);
    }

    /**
     * Determine whether the version is dated after today, so no client can
     * select it yet.
     *
     * @return bool
     */
    public function isStaged(): bool
    {
        return $this->date > now('UTC')->toDateString();
    }

    /**
     * Determine whether a client can select the version.
     *
     * @return bool
     */
    public function isSelectable(): bool
    {
        return !$this->retired && !$this->isStaged();
    }

    /**
     * Return where the version stands in its lifecycle today, retirement taking
     * precedence over staging and staging over deprecation.
     *
     * @return \SineMacula\ApiToolkit\Versioning\Enums\ApiVersionStatus
     */
    public function status(): ApiVersionStatus
    {
        return match (true) {
            $this->retired                                                                    => ApiVersionStatus::RETIRED,
            $this->isStaged()                                                                 => ApiVersionStatus::STAGED,
            $this->deprecatedAt !== null && $this->deprecatedAt <= now('UTC')->toDateString() => ApiVersionStatus::DEPRECATED,
            default                                                                           => ApiVersionStatus::SUPPORTED,
        };
    }

    /**
     * Determine whether the version is older than the given published one.
     *
     * @param  string  $date
     * @return bool
     *
     * @throws \InvalidArgumentException
     */
    public function isBefore(string $date): bool
    {
        return $this->date < $this->registry->get($date)->date;
    }

    /**
     * Determine whether the version is the given published one or newer.
     *
     * @param  string  $date
     * @return bool
     *
     * @throws \InvalidArgumentException
     */
    public function isAtLeast(string $date): bool
    {
        return $this->date >= $this->registry->get($date)->date;
    }
}
