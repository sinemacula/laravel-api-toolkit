<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Resources\FilterableUserResource;

/**
 * Fixture change renaming the user's full_name field to name, in the body it
 * accepts, the users it renders and the field errors it reports.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DowngradeUserFullName extends VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'The user full_name field is renamed to name.';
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
}
