<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;

/**
 * One breaking change, listed under the API version that introduces it.
 *
 * The application implements the newest version; a change keeps the older
 * versions working.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class VersionChange
{
    /** @var string The operation standing for every versioned operation */
    public const string EVERY_OPERATION = '*';

    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    abstract public function description(): string;

    /**
     * List the operations, by route name or Controller@action, whose requests
     * the change upgrades.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        return [];
    }

    /**
     * List the operations, by route name or Controller@action, that the version
     * introducing the change and every newer one no longer serve.
     *
     * @return list<string>
     */
    public function removesOperations(): array
    {
        return [];
    }

    /**
     * Upgrade a request to one of the change's operations from the version
     * before the change to the version introducing it.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedRequest  $request
     * @return void
     */
    public function upgradeRequest(VersionedRequest $request): void {}
}
