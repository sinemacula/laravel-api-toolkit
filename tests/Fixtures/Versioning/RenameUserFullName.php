<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change renaming the user's full_name field to name, in the body and
 * wherever the query names it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RenameUserFullName extends VersionChange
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
     * List the operations whose requests the change upgrades.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return ['users.index', 'users.store'];
    }

    /**
     * Rename full_name to name.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedRequest  $request
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     * @throws \JsonException
     */
    #[\Override]
    public function upgradeRequest(VersionedRequest $request): void
    {
        $request->rename('full_name', 'name');

        $query  = $request->query();
        $fields = $query->fields('filterable_users');

        if ($fields !== null) {
            $query->setFields('filterable_users', array_map(static fn (string $field): string => $field === 'full_name' ? 'name' : $field, $fields));
        }

        $query->renameOrder('full_name', 'name');
        $query->mapFilterFields(
            static fn (string $name, array $relations, bool $isRelation): string => $name === 'full_name' && $relations === [] && !$isRelation ? 'name' : $name,
        );
    }
}
