<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaNameCollisionGuard;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumDocumentation;

/**
 * Builds one components.schemas entry per referenced enum class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class EnumSchemaBuilder
{
    /** The keyword mapping each described case's value to its description */
    public const string DESCRIPTIONS_KEY = 'x-enumDescriptions';

    /**
     * Build the schema map for the referenced enums, keyed by component name.
     *
     * @param  list<class-string<\UnitEnum>>  $enums
     * @param  array<string, string>  $reserved
     * @return array<string, array<string, mixed>>
     */
    public function build(array $enums, array $reserved = []): array
    {
        $guard   = new SchemaNameCollisionGuard;
        $claimed = $reserved;
        $schemas = [];

        foreach ($enums as $enum) {

            $name = SchemaComponentName::fromClass($enum);

            $guard->claim($claimed, $name, $enum);

            $schemas[$name] = $this->schema($enum);
        }

        return $schemas;
    }

    /**
     * Build the enum's component schema: its title and description, then its
     * wire values in case declaration order and the descriptions of the cases
     * declaring one.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return array<string, mixed>
     */
    private function schema(string $enum): array
    {
        $schema      = ['title' => EnumDocumentation::title($enum)];
        $description = EnumDocumentation::description($enum);

        if ($description !== null) {
            $schema['description'] = $description;
        }

        $cases        = EnumDocumentation::cases($enum);
        $descriptions = array_filter(array_column($cases, 'description', 'value'), is_string(...));

        $schema['type'] = $this->backingType($enum);
        $schema['enum'] = array_column($cases, 'value');

        if ($descriptions !== []) {
            $schema[self::DESCRIPTIONS_KEY] = $descriptions;
        }

        return $schema;
    }

    /**
     * Resolve the JSON Schema type for the enum's backing type.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return string
     */
    private function backingType(string $enum): string
    {
        $backing = (new \ReflectionEnum($enum))->getBackingType();

        return $backing instanceof \ReflectionNamedType && $backing->getName() === 'int' ? 'integer' : 'string';
    }
}
