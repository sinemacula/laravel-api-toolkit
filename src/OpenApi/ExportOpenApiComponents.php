<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi;

use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposer;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Exports the toolkit's OpenAPI 3.2 document and summarises its contents.
 *
 * Counts are read from the assembled document, so pruned schemas are not
 * counted.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ExportOpenApiComponents
{
    /**
     * Create a new export use case.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\OpenApiAssembler  $assembler
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposer  $examples
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     */
    public function __construct(

        /** The assembler that builds the OpenAPI components document. */
        private OpenApiAssembler $assembler,

        /** The catalogue naming the resources whose schemas take an example. */
        private MetadataCatalogue $catalogue,

        /** The composer validating and generating the document's examples. */
        private ExampleComposer $examples = new ExampleComposer,

        /** The configuration naming the default audience. */
        private AudienceConfiguration $audiences = new AudienceConfiguration,
    ) {}

    /**
     * Assemble the document for the given audience, fitted to the given API
     * version, compose its examples and summarise the emission.
     *
     * With versioning enabled and no version given, the newest version not
     * retired is exported. A version is in effect throughout, so the rules
     * depending on it resolve as they would for its requests.
     *
     * @param  string|null  $audience
     * @param  string|null  $apiVersion
     * @return \SineMacula\ApiToolkit\OpenApi\ExportResult
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException
     */
    public function export(?string $audience = null, ?string $apiVersion = null): ExportResult
    {
        $audience = $audience === null || $audience === '' ? $this->audiences->defaultAudience() : $audience;
        $apiVersion ??= VersioningSettings::isEnabled() ? VersioningSettings::registry()->latest()?->date : null;

        if ($apiVersion === null) {
            return $this->compose($audience, null);
        }

        return ApiVersion::using($apiVersion, function () use ($audience, $apiVersion): ExportResult {
            try {
                return $this->compose($audience, ApiVersion::current());
            } catch (ExampleMismatchException $exception) {
                throw new ExampleMismatchException(sprintf('In the API version [%s] document: %s', $apiVersion, $exception->getMessage()), previous: $exception);
            }
        });
    }

    /**
     * Assemble the document and compose its examples.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion|null  $version
     * @return \SineMacula\ApiToolkit\OpenApi\ExportResult
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException
     */
    private function compose(string $audience, ?ApiVersion $version): ExportResult
    {
        $assembled   = $this->assembler->build($audience, $version);
        $resources   = $this->resourceSchemaNames($assembled->document);
        $composition = $this->examples->compose($assembled->document, $audience, $resources, $assembled->cursorColumns);
        $document    = $composition->document;

        return new ExportResult(
            document         : $document,
            operationCount   : $this->countOperations($document),
            resourceCount    : count($resources),
            parameterCount   : $this->countQueryParameters($document),
            errorExampleCount: $this->countComponents($document, 'examples'),
            skippedExamples  : $composition->skipped,
        );
    }

    /**
     * Count the operations across every path item and webhook of the assembled
     * document.
     *
     * @param  array<string, mixed>  $document
     * @return int
     */
    private function countOperations(array $document): int
    {
        $count = 0;

        foreach (['paths', 'webhooks'] as $section) {
            foreach (is_array($document[$section] ?? null) ? $document[$section] : [] as $operations) {
                $count += is_array($operations) ? count($operations) : 0;
            }
        }

        return $count;
    }

    /**
     * Name the document's resource component schemas, excluding envelope,
     * defined and enum schemas.
     *
     * @param  array<string, mixed>  $document
     * @return list<array-key>
     */
    private function resourceSchemaNames(array $document): array
    {
        $names = array_map(SchemaComponentName::fromResource(...), array_keys($this->catalogue->getResourceModels()));

        return array_keys(array_intersect_key($this->componentSection($document, 'schemas'), array_flip($names)));
    }

    /**
     * Count the document's query parameter components, leaving out the header
     * parameters its webhooks reference.
     *
     * @param  array<string, mixed>  $document
     * @return int
     */
    private function countQueryParameters(array $document): int
    {
        return count(array_filter(
            $this->componentSection($document, 'parameters'),
            static fn (mixed $parameter): bool => is_array($parameter) && ($parameter['in'] ?? null) === 'query',
        ));
    }

    /**
     * Count the entries in a named components section of the document.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $section
     * @return int
     */
    private function countComponents(array $document, string $section): int
    {
        return count($this->componentSection($document, $section));
    }

    /**
     * Resolve a named components section of the document, empty when missing.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $section
     * @return array<array-key, mixed>
     */
    private function componentSection(array $document, string $section): array
    {
        $components = $document['components'] ?? [];

        if (!is_array($components) || !is_array($components[$section] ?? null)) {
            return [];
        }

        return $components[$section];
    }
}
