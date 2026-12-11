<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use SineMacula\ApiToolkit\Versioning\Enums\ChangeKind;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;

/**
 * One change, listed under the API version that introduces it.
 *
 * The application implements the newest version; a change keeps the older
 * versions working. A change without hooks only documents itself.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class VersionChange
{
    /** @var string The operation standing for every versioned operation */
    public const string EVERY_OPERATION = '*';

    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    abstract public function title(): string;

    /**
     * Return the kind of change.
     *
     * @return \SineMacula\ApiToolkit\Versioning\Enums\ChangeKind
     */
    public function kind(): ChangeKind
    {
        return ChangeKind::BREAKING;
    }

    /**
     * Describe the change in Markdown, if the title needs more.
     *
     * @return string|null
     */
    public function description(): ?string
    {
        return null;
    }

    /**
     * List the operations, by route name, Controller@action or webhook name,
     * the change's note names, by default those of operations() and
     * removesOperations().
     *
     * @return list<string>
     */
    public function endpoints(): array
    {
        return array_values(array_unique(array_diff([...$this->operations(), ...$this->removesOperations()], [self::EVERY_OPERATION])));
    }

    /**
     * Show how a call looked before the change and looks after it, if at all.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ChangeMigration|null
     */
    public function migration(): ?ChangeMigration
    {
        return null;
    }

    /**
     * List the operations, by route name, Controller@action or webhook name,
     * whose requests the change upgrades and whose responses and errors it
     * downgrades; a webhook is never upgraded or downgraded at runtime.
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
     * List the operations, by route name, Controller@action or webhook name,
     * that the version introducing the change and every newer one no longer
     * serve or send.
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
