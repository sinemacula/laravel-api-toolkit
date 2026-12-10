<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;

/**
 * Collects the enum classes each audience's document carries.
 *
 * The registry fills only while a document is assembled and resets per
 * audience, so each audience is exported in turn. It also holds the enums of
 * schemas the document later prunes, so an enum is kept only where its
 * component survived into the document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ReferencedEnumCollector
{
    /**
     * Create a new referenced enum collector.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents  $exporter
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $registry
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     */
    public function __construct(

        /** Assembles a document, populating the enum registry as a side effect. */
        private ExportOpenApiComponents $exporter,

        /** Holds the enum classes the last assembled document referenced. */
        private EnumSchemaRegistry $registry,

        /** Resolves the configured audiences to assemble across. */
        private AudienceConfiguration $audiences,
    ) {}

    /**
     * Collect the enum classes each configured audience's document carries,
     * keyed by audience.
     *
     * @return array<string, list<class-string<\UnitEnum>>>
     */
    public function collect(): array
    {
        $names = $this->audiences->names();
        $names = $names === [] ? [$this->audiences->defaultAudience()] : $names;

        $collected = [];

        foreach ($names as $audience) {
            $collected[$audience] = $this->carriedBy($audience);
        }

        return $collected;
    }

    /**
     * List the enum classes whose component the audience's document keeps.
     *
     * @param  string  $audience
     * @return list<class-string<\UnitEnum>>
     */
    private function carriedBy(string $audience): array
    {
        $components = $this->exporter->export($audience)->document['components'] ?? null;
        $schemas    = is_array($components) && is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        $enums      = [];

        foreach ($this->registry->classes() as $enum) {
            $enums[SchemaComponentName::fromClass($enum)] = $enum;
        }

        return array_values(array_intersect_key($enums, $schemas));
    }
}
