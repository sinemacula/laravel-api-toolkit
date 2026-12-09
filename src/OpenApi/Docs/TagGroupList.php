<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\DocKind;
use SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;

/**
 * Builds the x-tagGroups extension of an audience's document.
 *
 * Groups keep their configured order and hold only the tags the audience uses.
 * The tags no group lists form a trailing default group, as renderers hide a
 * tag that is in no group. Descriptions are read from `tag-groups/<name>.md`.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class TagGroupList
{
    /** The message for a group naming a tag no audience uses */
    private const string UNUSED_MESSAGE = 'Unable to export the OpenAPI tag groups: api-toolkit.openapi.tag_groups.%s names [%s], which no audience uses.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\TagList  $tags
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\KeyedDocFiles  $files
     */
    public function __construct(

        /** The tag list whose order the default group follows. */
        private TagList $tags = new TagList,

        /** The resolver of the keyed description files. */
        private KeyedDocFiles $files = new KeyedDocFiles,
    ) {}

    /**
     * Build the audience's tag groups, or null when no group is configured or
     * the audience uses no tag.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return list<array{name: string, description?: string, tags: list<string>}>|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     */
    public function for(string $audience, DocumentedRoutes $routes): ?array
    {
        $groups       = OpenApiSettings::tagGroups();
        $default      = OpenApiSettings::defaultTagGroup();
        $names        = $groups === [] ? [] : [...array_map('strval', array_keys($groups)), $default];
        $descriptions = $this->files->resolve(DocKind::TAG_GROUP, array_fill_keys($routes->audiences(), $names), $audience);

        if ($groups === []) {
            return null;
        }

        $this->assertUsed($groups, $routes);

        $used     = $routes->tags($audience);
        $exported = [];

        foreach ($groups as $name => $tags) {

            $tags = array_values(array_intersect($tags, $used));

            if ($tags === []) {
                continue;
            }

            $exported[] = self::group((string) $name, $tags, $descriptions);
        }

        $ungrouped = $this->tags->order(array_diff($used, ...array_values($groups)));

        if ($ungrouped !== []) {
            $exported[] = self::group($default, $ungrouped, $descriptions);
        }

        return $exported === [] ? null : $exported;
    }

    /**
     * Build a group, describing it if its description is non-empty.
     *
     * @param  string  $name
     * @param  list<string>  $tags
     * @param  array<string, string>  $descriptions
     * @return array{name: string, description?: string, tags: list<string>}
     */
    private static function group(string $name, array $tags, array $descriptions): array
    {
        $description = $descriptions[$name] ?? '';

        return ['name' => $name, ...($description === '' ? [] : ['description' => $description]), 'tags' => $tags];
    }

    /**
     * Assert that every grouped tag is used by some audience.
     *
     * @param  array<array-key, list<string>>  $groups
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     */
    private function assertUsed(array $groups, DocumentedRoutes $routes): void
    {
        $used = array_merge(...array_map($routes->tags(...), $routes->audiences()));

        foreach ($groups as $name => $tags) {

            $unused = array_diff($tags, $used);

            if ($unused !== []) {
                throw new TagConfigurationException(sprintf(self::UNUSED_MESSAGE, $name, reset($unused)));
            }
        }
    }
}
