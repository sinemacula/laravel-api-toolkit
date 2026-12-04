<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change renaming the user's articles relation to posts, wherever the
 * query names it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RenameUserArticles extends VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'The user articles relation is renamed to posts.';
    }

    /**
     * List the operations whose requests the change upgrades.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return ['users.index'];
    }

    /**
     * Rename articles to posts.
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
        $query  = $request->query();
        $fields = $query->fields('filterable_users');

        if ($fields !== null) {
            $query->setFields('filterable_users', array_map(static fn (string $field): string => $field === 'articles' ? 'posts' : $field, $fields));
        }

        $query->mapFilterFields(static fn (string $name, array $relations, bool $isRelation): string => $name === 'articles' && $relations === [] && $isRelation ? 'posts' : $name);
    }
}
