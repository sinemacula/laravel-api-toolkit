<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\DocKind;
use SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;

/**
 * Builds the top-level tags list of an audience's document.
 *
 * The configured order leads and the remaining tags follow in natural,
 * case-insensitive order. Descriptions are read from `tags/<name>.md`.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class TagList
{
    /** The message for a tag order naming a tag twice */
    private const string MALFORMED_MESSAGE = 'Unable to export the OpenAPI tags: api-toolkit.openapi.tags must name each tag once.';

    /** The message for a tag setting naming a tag no audience uses */
    private const string UNUSED_MESSAGE = 'Unable to export the OpenAPI tags: api-toolkit.openapi.%s names [%s], which no audience uses.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\KeyedDocFiles  $files
     */
    public function __construct(

        /** The resolver of the keyed description files. */
        private KeyedDocFiles $files = new KeyedDocFiles,
    ) {}

    /**
     * Build the audience's tag list, or null when no tag order, tag group or
     * tag extension is configured and no tag file exists, or the audience uses
     * no tag.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return list<array<string, mixed>>|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     */
    public function for(string $audience, DocumentedRoutes $routes): ?array
    {
        $order      = $this->configuredOrder();
        $extensions = OpenApiExtensionSettings::tagExtensions();

        if ($order === [] && $extensions === [] && OpenApiSettings::tagGroups() === [] && $this->files->files(DocKind::TAG) === []) {
            return null;
        }

        $keys = [];

        foreach ($routes->audiences() as $name) {
            $keys[$name] = $routes->tags($name);
        }

        $used = array_merge(...array_values($keys));

        $this->assertUsed($order, $used, 'tags');
        $this->assertUsed(array_map('strval', array_keys($extensions)), $used, 'tag_extensions');

        $descriptions = $this->files->resolve(DocKind::TAG, $keys, $audience);
        $tags         = $this->order($routes->tags($audience));

        if ($tags === []) {
            return null;
        }

        return array_map(
            static fn (string $tag): array => [
                'name' => $tag,
                ...(($descriptions[$tag] ?? '') === '' ? [] : ['description' => $descriptions[$tag]]),
                ...($extensions[$tag] ?? []),
            ],
            $tags,
        );
    }

    /**
     * Order the tags: the configured ones first, then the rest by natural,
     * case-insensitive comparison.
     *
     * @param  array<array-key, string>  $tags
     * @return list<string>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     */
    public function order(array $tags): array
    {
        $order = $this->configuredOrder();
        $rest  = array_diff($tags, $order);

        usort($rest, static fn (string $a, string $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));

        return [...array_intersect($order, $tags), ...$rest];
    }

    /**
     * Read the configured tag order, failing when it is malformed.
     *
     * @return list<string>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     */
    private function configuredOrder(): array
    {
        $order = OpenApiSettings::tags();

        if (array_unique($order) !== $order) {
            throw new TagConfigurationException(self::MALFORMED_MESSAGE);
        }

        return $order;
    }

    /**
     * Assert that every tag the setting names is used by some audience.
     *
     * @param  list<string>  $tags
     * @param  list<string>  $used
     * @param  string  $setting
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     */
    private function assertUsed(array $tags, array $used, string $setting): void
    {
        foreach ($tags as $tag) {
            if (!in_array($tag, $used, true)) {
                throw new TagConfigurationException(sprintf(self::UNUSED_MESSAGE, $setting, $tag));
            }
        }
    }
}
