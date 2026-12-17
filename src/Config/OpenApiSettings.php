<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Config;

use SineMacula\ApiToolkit\Enums\AudiencePosture;
use SineMacula\ApiToolkit\Enums\OperationOrder;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * The typed OpenAPI exporter settings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class OpenApiSettings
{
    /** @var string What a security driver mapping accepts */
    private const string SCHEME = 'an array with a non-empty string name and an array definition';

    /** @var string What a driver mapping to an already declared scheme accepts */
    private const string SHARED_SCHEME = 'the %s definition the %s driver declares';

    /** @var string A namespace without its boundary backslashes */
    private const string NAMESPACE = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/';

    /** @var string What a tag namespace map is keyed by */
    private const string NAMESPACE_KEYS = 'a map keyed by namespace prefixes';

    /** @var string What a tag namespace key naming an earlier key's namespace accepts */
    private const string DISTINCT_NAMESPACE = 'a namespace prefix distinct from the earlier key "%s" after normalisation';

    /** @var string What the tag groups accept */
    private const string TAG_GROUPS = 'a map of non-empty group names to lists of tags';

    /** @var string What a tag group accepts */
    private const string TAG_GROUP = 'a non-empty list of non-empty strings';

    /** @var string What a tag another group already lists accepts */
    private const string GROUPED_TAG = 'a tag not already listed by the %s group';

    /** @var string What a tag named like another group accepts */
    private const string GROUP_NAMED_TAG = 'a tag not named like another group';

    /** @var list<string> The keys an audience may declare */
    private const array AUDIENCE_KEYS = ['posture', 'info', 'info_extensions', 'servers'];

    /** @var list<string> The keys an info block may declare */
    private const array INFO_KEYS = ['title', 'version', 'summary', 'description'];

    /**
     * Return the path the OpenAPI document is written to by default.
     *
     * @return string
     */
    public static function output(): string
    {
        return ToolkitConfig::readString('openapi.output');
    }

    /**
     * Return the directory of the OpenAPI Markdown documentation.
     *
     * @return string
     */
    public static function docsPath(): string
    {
        return ToolkitConfig::readString('openapi.docs_path');
    }

    /**
     * Return the audience exported by default.
     *
     * @return string
     */
    public static function defaultAudience(): string
    {
        return ToolkitConfig::readString('openapi.default_audience');
    }

    /**
     * Return the default OpenAPI info block.
     *
     * @return array<string, string>
     */
    public static function info(): array
    {
        return self::checkedInfo(ToolkitConfig::key('openapi.info'), ToolkitConfig::readMap('openapi.info'));
    }

    /**
     * Return the global OpenAPI servers, validated where they are exported.
     *
     * @return array<array-key, mixed>
     */
    public static function servers(): array
    {
        return ToolkitConfig::readMap('openapi.servers');
    }

    /**
     * Determine whether every operation is exported with an operationId.
     *
     * @return bool
     */
    public static function shouldExportOperationIds(): bool
    {
        return ToolkitConfig::readBoolean('openapi.operation_ids');
    }

    /**
     * Return the order of the exported paths and their operations.
     *
     * @return \SineMacula\ApiToolkit\Enums\OperationOrder
     */
    public static function operationOrder(): OperationOrder
    {
        return ToolkitConfig::readEnum('openapi.operation_order', OperationOrder::class);
    }

    /**
     * Return the configured order of the exported tags.
     *
     * @return list<string>
     */
    public static function tags(): array
    {
        return ToolkitConfig::readList('openapi.tags');
    }

    /**
     * Return the tags keyed by the namespace prefix they group, each prefix
     * ending in a single backslash.
     *
     * @return array<string, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function tagNamespaces(): array
    {
        $key  = ToolkitConfig::key('openapi.tag_namespaces');
        $tags = [];
        $keys = [];

        foreach (ToolkitConfig::readMap('openapi.tag_namespaces') as $namespace => $tag) {

            $prefix = self::namespacePrefix($key, $namespace);

            if (!is_string($tag) || $tag === '') {
                throw InvalidConfigurationException::mustBe($key . '.' . $namespace, ToolkitConfig::A_NON_EMPTY_STRING, $tag);
            }

            if (isset($keys[$prefix])) {
                throw InvalidConfigurationException::mustBe($key . '.' . $namespace, sprintf(self::DISTINCT_NAMESPACE, $keys[$prefix]), $namespace);
            }

            $keys[$prefix] = $namespace;
            $tags[$prefix] = $tag;
        }

        return $tags;
    }

    /**
     * Return the tags grouped under each group name, refusing a tag listed
     * twice or named like a group other than its own.
     *
     * @return array<array-key, list<string>>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function tagGroups(): array
    {
        $groups = ToolkitConfig::readMap('openapi.tag_groups');

        if (($groups !== [] && array_is_list($groups)) || array_key_exists('', $groups)) {
            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.tag_groups'), self::TAG_GROUPS, $groups);
        }

        $checked = [];

        foreach ($groups as $name => $tags) {

            $key  = 'openapi.tag_groups.' . $name;
            $tags = ToolkitConfig::checkedList($key, $tags, self::TAG_GROUP);

            if ($tags === []) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key($key), self::TAG_GROUP, $tags);
            }

            $checked[$name] = $tags;
        }

        self::assertTagsListedOnce($checked);

        return $checked;
    }

    /**
     * Return the name of the group holding the tags no group lists, refusing a
     * name a configured group or grouped tag takes.
     *
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function defaultTagGroup(): string
    {
        $default = ToolkitConfig::readString('openapi.default_tag_group');
        $groups  = self::tagGroups();

        if (array_key_exists($default, $groups)) {
            $expectation = sprintf('a name no group in %s takes', ToolkitConfig::key('openapi.tag_groups'));

            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.default_tag_group'), $expectation, $default);
        }

        if (in_array($default, array_merge(...array_values($groups)), true)) {
            $expectation = sprintf('a name no tag in %s takes', ToolkitConfig::key('openapi.tag_groups'));

            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.default_tag_group'), $expectation, $default);
        }

        return $default;
    }

    /**
     * Return the audiences keyed by name, each checked for shape; servers are
     * validated where they are exported.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public static function audiences(): array
    {
        $audiences = [];

        foreach (ToolkitConfig::readMap('openapi.audiences') as $name => $audience) {
            $audiences[$name] = self::checkedAudience(ToolkitConfig::key('openapi.audiences.' . $name), $audience);
        }

        return $audiences;
    }

    /**
     * Return the security scheme mappings keyed by auth driver, refusing two
     * drivers that give one scheme name different definitions.
     *
     * @return array<string, array{name: string, definition: array<string, mixed>}>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function securityDrivers(): array
    {
        $schemes = [];
        $owners  = [];

        foreach (ToolkitConfig::readMap('openapi.security.drivers') as $driver => $scheme) {

            if (!is_string($driver) || !self::isScheme($scheme)) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.security.drivers.' . $driver), self::SCHEME, $scheme);
            }

            $owner = $owners[$scheme['name']] ??= $driver;

            if ($owner !== $driver && $schemes[$owner]['definition'] !== $scheme['definition']) {
                $key = ToolkitConfig::key('openapi.security.drivers.' . $driver . '.definition');

                throw InvalidConfigurationException::mustBe($key, sprintf(self::SHARED_SCHEME, $scheme['name'], $owner), $scheme['definition']);
            }

            $schemes[$driver] = ['name' => $scheme['name'], 'definition' => $scheme['definition']];
        }

        return $schemes;
    }

    /**
     * Return the namespace prefixes left out of every OpenAPI document.
     *
     * @return list<string>
     */
    public static function excludedNamespaces(): array
    {
        return ToolkitConfig::readList('openapi.exclude.namespaces');
    }

    /**
     * Return the extra namespaces scanned for documented ApiExceptions.
     *
     * @return list<string>
     */
    public static function exceptionNamespaces(): array
    {
        return ToolkitConfig::readList('openapi.exception_namespaces');
    }

    /**
     * Assert that no tag is listed twice, within a group or across groups, and
     * that none takes the name of a group other than its own, as a group is
     * exported as a tag of its name.
     *
     * @param  array<array-key, list<string>>  $groups
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function assertTagsListedOnce(array $groups): void
    {
        $owners = [];

        foreach ($groups as $name => $tags) {
            foreach ($tags as $index => $tag) {

                $key = ToolkitConfig::key('openapi.tag_groups.' . $name . '.' . $index);

                if (array_key_exists($tag, $owners)) {
                    throw InvalidConfigurationException::mustBe($key, sprintf(self::GROUPED_TAG, $owners[$tag]), $tag);
                }

                if (array_key_exists($tag, $groups) && $tag !== (string) $name) {
                    throw InvalidConfigurationException::mustBe($key, self::GROUP_NAMED_TAG, $tag);
                }

                $owners[$tag] = $name;
            }
        }
    }

    /**
     * Determine whether a driver mapping carries a name and a definition.
     *
     * @param  mixed  $scheme
     * @return bool
     *
     * @phpstan-assert-if-true array{name: non-empty-string, definition: array<string, mixed>} $scheme
     */
    private static function isScheme(mixed $scheme): bool
    {
        return is_array($scheme)
            && is_string($scheme['name'] ?? null)
            && $scheme['name'] !== ''
            && is_array($scheme['definition'] ?? null);
    }

    /**
     * Normalise a tag namespace key to its prefix with one trailing backslash.
     *
     * @param  string  $key
     * @param  int|string  $namespace
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function namespacePrefix(string $key, int|string $namespace): string
    {
        $trimmed = is_string($namespace) ? trim($namespace, '\\') : '';

        if (preg_match(self::NAMESPACE, $trimmed) !== 1) {
            throw InvalidConfigurationException::mustBe($key, self::NAMESPACE_KEYS, $namespace);
        }

        return $trimmed . '\\';
    }

    /**
     * Check an audience definition for shape.
     *
     * @param  string  $key
     * @param  mixed  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function checkedAudience(string $key, mixed $audience): array
    {
        if (!is_array($audience)) {
            throw InvalidConfigurationException::mustBe($key, ToolkitConfig::AN_ARRAY, $audience);
        }

        foreach (array_keys($audience) as $name) {
            if (!in_array($name, self::AUDIENCE_KEYS, true)) {
                throw InvalidConfigurationException::unknown($key . '.' . $name);
            }
        }

        $posture = $audience['posture'] ?? null;

        if ($posture !== null && (!is_string($posture) || AudiencePosture::tryFrom($posture) === null)) {
            throw InvalidConfigurationException::mustBe($key . '.posture', 'one of allowlist, blocklist', $posture);
        }

        if (array_key_exists('info', $audience)) {
            self::checkedInfo($key . '.info', $audience['info']);
        }

        if (array_key_exists('info_extensions', $audience)) {
            OpenApiExtensionSettings::checked($key . '.info_extensions', $audience['info_extensions']);
        }

        /** @var array<string, mixed> */
        return $audience;
    }

    /**
     * Check an info block for shape.
     *
     * @param  string  $key
     * @param  mixed  $info
     * @return array<string, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function checkedInfo(string $key, mixed $info): array
    {
        if (!is_array($info)) {
            throw InvalidConfigurationException::mustBe($key, ToolkitConfig::AN_ARRAY, $info);
        }

        foreach ($info as $name => $value) {

            if (!in_array($name, self::INFO_KEYS, true)) {
                throw InvalidConfigurationException::unknown($key . '.' . $name);
            }

            if (!is_string($value) || $value === '') {
                throw InvalidConfigurationException::mustBe($key . '.' . $name, ToolkitConfig::A_NON_EMPTY_STRING, $value);
            }
        }

        return $info;
    }
}
