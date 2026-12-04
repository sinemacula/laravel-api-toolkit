<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Config;

use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Versioning\ApiVersionRegistry;

/**
 * The typed API versioning settings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class VersioningSettings
{
    /** @var string The characters an HTTP header name may hold */
    private const string TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

    /**
     * Determine whether API versions are negotiated.
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return ToolkitConfig::readBoolean('versioning.enabled');
    }

    /**
     * Return the request header naming the API version.
     *
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function header(): string
    {
        $header = ToolkitConfig::readString('versioning.header');

        if (preg_match(self::TOKEN, $header) !== 1) {
            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('versioning.header'), 'an HTTP header name', $header);
        }

        return $header;
    }

    /**
     * Return the middleware group whose routes negotiate a version.
     *
     * @return string
     */
    public static function group(): string
    {
        return ToolkitConfig::readString('versioning.group');
    }

    /**
     * Return the version used without a header or pinned version, if any.
     *
     * @return string|null
     */
    public static function fallback(): ?string
    {
        return ToolkitConfig::readNullableString('versioning.fallback');
    }

    /**
     * Return the registry of published versions.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry
     */
    public static function registry(): ApiVersionRegistry
    {
        return ApiVersionRegistry::from(ToolkitConfig::readMap('versioning.versions'));
    }
}
