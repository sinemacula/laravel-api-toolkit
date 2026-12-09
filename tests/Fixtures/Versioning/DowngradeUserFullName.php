<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Enums\ChangeKind;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Resources\FilterableUserResource;

/**
 * Fixture change renaming the user's full_name field to name, in the body it
 * accepts, the users it renders, the field errors it reports and the schema it
 * documents.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DowngradeUserFullName extends VersionChange
{
    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    #[\Override]
    public function title(): string
    {
        return 'The user full_name field is renamed to name wherever a user is rendered.';
    }

    /**
     * Return the kind of change.
     *
     * @return \SineMacula\ApiToolkit\Versioning\Enums\ChangeKind
     */
    #[\Override]
    public function kind(): ChangeKind
    {
        return ChangeKind::CHANGED;
    }

    /**
     * List the operations whose requests and errors the change reshapes.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return ['users.store'];
    }

    /**
     * List the resources the change downgrades.
     *
     * @return list<class-string>
     */
    #[\Override]
    public function schemas(): array
    {
        return [FilterableUserResource::class];
    }

    /**
     * Rename full_name to name.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedRequest  $request
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    #[\Override]
    public function upgradeRequest(VersionedRequest $request): void
    {
        $request->rename('full_name', 'name');
    }

    /**
     * Rename name back to full_name.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  $node
     * @return void
     */
    #[\Override]
    public function downgradeResource(ResourceNode $node): void
    {
        $node->rename('name', 'full_name');
    }

    /**
     * Report a name error against full_name.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedError  $error
     * @return void
     */
    #[\Override]
    public function downgradeError(VersionedError $error): void
    {
        $meta = $error->meta();

        if (!array_key_exists('name', $meta)) {
            return;
        }

        $meta['full_name'] = $meta['name'];

        unset($meta['name']);

        $error->setMeta($meta);
    }

    /**
     * Document the user's name field, and its default selection, as full_name.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument  $document
     * @return void
     */
    #[\Override]
    public function downgradeOpenApi(VersionedDocument $document): void
    {
        $document->schema(FilterableUserResource::class, static function (array $schema): array {

            $rename = static fn (int|string $field): int|string => $field === 'name' ? 'full_name' : $field;
            $fields = static fn (mixed $fields): array => array_map($rename, array_filter(is_array($fields) ? $fields : [], is_string(...)));

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

            $schema['properties']       = array_combine(array_map($rename, array_keys($properties)), $properties);
            $schema['required']         = $fields($schema['required'] ?? []);
            $schema['x-default-fields'] = $fields($schema['x-default-fields'] ?? []);

            return $schema;
        });
    }
}
