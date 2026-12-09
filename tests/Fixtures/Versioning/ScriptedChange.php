<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change whose scope and downgrade hooks are given as closures.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ScriptedChange extends VersionChange
{
    /**
     * Constructor.
     *
     * @param  list<string>  $operationNames
     * @param  list<class-string>  $schemaClasses
     * @param  (\Closure(\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode): void)|null  $onResource
     * @param  (\Closure(\SineMacula\ApiToolkit\Versioning\Http\VersionedResponse): void)|null  $onResponse
     * @param  (\Closure(\SineMacula\ApiToolkit\Versioning\Http\VersionedError): void)|null  $onError
     * @param  (\Closure(\SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument): void)|null  $onDocument
     * @param  list<string>|null  $endpointNames
     */
    public function __construct(

        /** The operations the change names */
        private readonly array $operationNames = [],

        /** The resources the change downgrades */
        private readonly array $schemaClasses = [],

        /** The resource hook */
        private readonly ?\Closure $onResource = null,

        /** The response hook */
        private readonly ?\Closure $onResponse = null,

        /** The error hook */
        private readonly ?\Closure $onError = null,

        /** The document hook */
        private readonly ?\Closure $onDocument = null,

        /** The operations the change's note names, if not those it names */
        private readonly ?array $endpointNames = null,
    ) {}

    /**
     * Summarise the change in one line.
     *
     * @return string
     */
    #[\Override]
    public function title(): string
    {
        return 'A change scripted by the test.';
    }

    /**
     * List the operations the change names.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return $this->operationNames;
    }

    /**
     * List the resources the change downgrades.
     *
     * @return list<class-string>
     */
    #[\Override]
    public function schemas(): array
    {
        return $this->schemaClasses;
    }

    /**
     * List the operations the change's note names.
     *
     * @return list<string>
     */
    #[\Override]
    public function endpoints(): array
    {
        return $this->endpointNames ?? parent::endpoints();
    }

    /**
     * Run the resource hook.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  $node
     * @return void
     */
    #[\Override]
    public function downgradeResource(ResourceNode $node): void
    {
        $this->onResource?->__invoke($node);
    }

    /**
     * Run the response hook.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse  $response
     * @return void
     */
    #[\Override]
    public function downgradeResponse(VersionedResponse $response): void
    {
        $this->onResponse?->__invoke($response);
    }

    /**
     * Run the error hook.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedError  $error
     * @return void
     */
    #[\Override]
    public function downgradeError(VersionedError $error): void
    {
        $this->onError?->__invoke($error);
    }

    /**
     * Run the document hook.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument  $document
     * @return void
     */
    #[\Override]
    public function downgradeOpenApi(VersionedDocument $document): void
    {
        $this->onDocument?->__invoke($document);
    }
}
