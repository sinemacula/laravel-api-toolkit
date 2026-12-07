<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

use SineMacula\ApiToolkit\OpenApi\Docs\Enums\DocKind;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;

/**
 * Describes the resource schemas from the files under `schemas/<name>.md`.
 *
 * Every audience's files are matched against every resource schema, so a file
 * for a resource an audience's document does not reach is accepted and unused.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SchemaDescriptions
{
    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\KeyedDocFiles  $files
     */
    public function __construct(

        /** The resolver of the keyed description files. */
        private KeyedDocFiles $files = new KeyedDocFiles,
    ) {}

    /**
     * Lead each of the resource schemas with the audience's description of it,
     * if it has a non-empty one.
     *
     * @template TName of array-key
     *
     * @param  array<TName, array<string, mixed>>  $schemas
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return array<TName, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     */
    public function describe(array $schemas, string $audience, DocumentedRoutes $routes): array
    {
        $names        = array_map('strval', array_keys($schemas));
        $descriptions = $this->files->resolve(DocKind::SCHEMA, array_fill_keys($routes->audiences(), $names), $audience);

        foreach ($schemas as $name => $schema) {

            $description = $descriptions[$name] ?? '';

            if ($description === '') {
                continue;
            }

            $schemas[$name] = ['description' => $description, ...$schema];
        }

        return $schemas;
    }
}
