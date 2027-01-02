<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaNameCollisionGuard;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaTitle;
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;

/**
 * Builds one titled components.schemas entry per DefinesSchema class the
 * document references, directly or through another's schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DefinedSchemaBuilder
{
    /** The message describing an enum referenced both as a shape and as an enum */
    private const string ENUM_SHAPE_MESSAGE = 'The OpenAPI component schema name "%s" is derived by [%s] both as an enum and as a'
        . ' #[ResponseSchema] shape. Declare the response shape on a class that is not an enum.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver  $references
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry  $definedSchemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     */
    public function __construct(

        /** The resolver of the classes a schema references. */
        private SchemaReferenceResolver $references,

        /** The registry collecting DefinesSchema classes referenced by a $ref. */
        private DefinedSchemaRegistry $definedSchemas,

        /** The registry collecting enum classes referenced by a $ref. */
        private EnumSchemaRegistry $enums,
    ) {}

    /**
     * Build the schema map for the registered classes and every class their
     * schemas reference, claiming each name.
     *
     * A title the fragment declares replaces the default title. A class also
     * referenced as an enum fails, since both schemas derive its one name.
     *
     * @param  array<string, string>  $claimed
     * @return array<string, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     */
    public function build(array &$claimed): array
    {
        $fragments = [];

        while (($pending = array_diff($this->definedSchemas->classes(), array_keys($fragments))) !== []) {
            foreach ($pending as $class) {
                $fragments[$class] = $this->references->resolve($class::schema(), $class);
            }
        }

        $enums   = $this->enums->classes();
        $guard   = new SchemaNameCollisionGuard;
        $schemas = [];

        foreach ($fragments as $class => $fragment) {

            $name = SchemaComponentName::fromClass($class);

            if (in_array($class, $enums, true)) {
                throw new SchemaNameCollisionException(sprintf(self::ENUM_SHAPE_MESSAGE, $name, $class));
            }

            $guard->claim($claimed, $name, $class);

            $schemas[$name] = ['title' => SchemaTitle::ofClass($class, $name), ...$fragment];
        }

        return $schemas;
    }
}
