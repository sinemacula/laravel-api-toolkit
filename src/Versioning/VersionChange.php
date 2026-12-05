<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;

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
     * the change upgrades and whose responses and errors it downgrades.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        return [];
    }

    /**
     * List the resources, by class, whose every node the change downgrades, on
     * any versioned operation.
     *
     * @return list<class-string>
     */
    public function schemas(): array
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

    /**
     * Downgrade one node of a resource the change lists from the version
     * introducing the change to the version before it.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  $node
     * @return void
     */
    public function downgradeResource(ResourceNode $node): void {}

    /**
     * Downgrade a response or error from one of the change's operations from
     * the version introducing the change to the version before it.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse  $response
     * @return void
     */
    public function downgradeResponse(VersionedResponse $response): void {}

    /**
     * Downgrade an error from one of the change's operations from the version
     * introducing the change to the version before it.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedError  $error
     * @return void
     */
    public function downgradeError(VersionedError $error): void {}

    /**
     * Downgrade an OpenAPI document from the version introducing the change to
     * the version before it.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument  $document
     * @return void
     */
    public function downgradeOpenApi(VersionedDocument $document): void {}
}
