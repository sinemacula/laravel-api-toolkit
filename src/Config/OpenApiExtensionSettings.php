<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Config;

use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * The typed OpenAPI specification extension settings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class OpenApiExtensionSettings
{
    /** @var string What the tag extensions are keyed by */
    private const string TAG_NAMES = 'a map keyed by non-empty tag names';

    /** @var string What a tag's extensions accept */
    private const string TAG_EXTENSIONS = 'a non-empty map of extension names to values';

    /** @var string What an extension map is keyed by */
    private const string NAMES = 'a map keyed by extension names starting with x-';

    /** @var string What an extension value accepts */
    private const string VALUE = 'plain JSON data: null, scalars, arrays and stdClass objects JSON can encode';

    /** @var string What the error code groups are keyed by */
    private const string ERROR_CODE_ENUMS = 'a map keyed by enums implementing ' . ErrorCodeInterface::class;

    /** @var string What each error code group key must name */
    private const string ONE_KEY_PER_ENUM = 'a map naming each enum once';

    /** @var int The deepest an extension value nests and still survives the export's JSON round trip */
    private const int DEPTH = 508;

    /**
     * Return the specification extensions of every audience's info block.
     *
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function infoExtensions(): array
    {
        return self::checked(ToolkitConfig::key('openapi.info_extensions'), ToolkitConfig::readMap('openapi.info_extensions'));
    }

    /**
     * Return the specification extensions of each tag, keyed by tag name.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function tagExtensions(): array
    {
        $key  = ToolkitConfig::key('openapi.tag_extensions');
        $tags = ToolkitConfig::readMap('openapi.tag_extensions');

        if (array_key_exists('', $tags)) {
            throw InvalidConfigurationException::mustBe($key, self::TAG_NAMES, '');
        }

        foreach ($tags as $tag => $extensions) {

            if ($extensions === []) {
                throw InvalidConfigurationException::mustBe($key . '.' . $tag, self::TAG_EXTENSIONS, $extensions);
            }

            self::checked($key . '.' . $tag, $extensions);
        }

        /** @var array<array-key, array<string, mixed>> */
        return $tags;
    }

    /**
     * Determine whether the document lists its error codes as x-error-codes.
     *
     * @return bool
     */
    public static function shouldExportErrorCodes(): bool
    {
        return ToolkitConfig::readBoolean('openapi.error_codes');
    }

    /**
     * Determine whether a versioned document describes the version's lifecycle
     * and lists every published version as x-api-versions.
     *
     * @return bool
     */
    public static function shouldExportApiVersions(): bool
    {
        return ToolkitConfig::readBoolean('openapi.api_versions');
    }

    /**
     * Return the tag group of each error-code enum's codes, keyed by the enum.
     *
     * @return array<class-string<\SineMacula\ApiToolkit\Contracts\ErrorCodeInterface>, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function errorCodeGroups(): array
    {
        $groups = OpenApiSettings::tagGroups();
        $mapped = [];

        foreach (ToolkitConfig::readMap('openapi.error_code_groups') as $enum => $group) {

            if (!is_string($enum) || !self::isErrorCodeEnum($enum)) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.error_code_groups'), self::ERROR_CODE_ENUMS, $enum);
            }

            if (!(is_string($group) || is_int($group)) || !array_key_exists($group, $groups)) {
                $expectation = sprintf('a group in %s', ToolkitConfig::key('openapi.tag_groups'));

                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.error_code_groups.' . $enum), $expectation, $group);
            }

            /** @var class-string<\SineMacula\ApiToolkit\Contracts\ErrorCodeInterface> $class */
            $class = ltrim($enum, '\\');

            if (array_key_exists($class, $mapped)) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.error_code_groups'), self::ONE_KEY_PER_ENUM, $enum);
            }

            $mapped[$class] = (string) $group;
        }

        return $mapped;
    }

    /**
     * Check a map of specification extensions for shape.
     *
     * @param  string  $key
     * @param  mixed  $extensions
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function checked(string $key, mixed $extensions): array
    {
        if (!is_array($extensions)) {
            throw InvalidConfigurationException::mustBe($key, ToolkitConfig::AN_ARRAY, $extensions);
        }

        foreach ($extensions as $name => $value) {

            if (!is_string($name) || !str_starts_with($name, 'x-') || preg_match('//u', $name) !== 1) {
                throw InvalidConfigurationException::mustBe($key, self::NAMES, $name);
            }

            if (!self::isPlainData($value) || !self::survivesJson($value)) {
                throw InvalidConfigurationException::mustBe($key . '.' . $name, self::VALUE, $value);
            }
        }

        /** @var array<string, mixed> */
        return $extensions;
    }

    /**
     * Determine whether the given name is an error-code enum's class name,
     * written in the class's own letter case.
     *
     * @param  string  $name
     * @return bool
     *
     * @phpstan-assert-if-true class-string<\SineMacula\ApiToolkit\Contracts\ErrorCodeInterface> $name
     */
    private static function isErrorCodeEnum(string $name): bool
    {
        return enum_exists($name) && is_subclass_of($name, ErrorCodeInterface::class) && (new \ReflectionEnum($name))->getName() === ltrim($name, '\\');
    }

    /**
     * Determine whether a value is null, a scalar, or arrays and stdClass
     * objects of such values nested no deeper than an extension may be.
     *
     * @param  mixed  $value
     * @return bool
     */
    private static function isPlainData(mixed $value): bool
    {
        $pending = [[$value, 0]];

        while ($pending !== []) {

            [$node, $depth] = array_pop($pending);

            if (is_array($node) || get_debug_type($node) === \stdClass::class) {

                if ($depth === self::DEPTH) {
                    return false;
                }

                array_push($pending, ...array_map(static fn (mixed $member): array => [$member, $depth + 1], array_values((array) $node)));
            } elseif ($node !== null && !is_scalar($node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether a value survives the export's JSON encode and decode,
     * which refuses a key starting with a null byte as a property name.
     *
     * @param  mixed  $value
     * @return bool
     */
    private static function survivesJson(mixed $value): bool
    {
        try {
            json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return true;
    }
}
