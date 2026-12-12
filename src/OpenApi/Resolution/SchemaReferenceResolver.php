<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumDocumentation;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use SineMacula\ApiToolkit\Support\PureEnumName;

/**
 * Replaces each SchemaReference in a schema fragment with the schema of the
 * class it names, registering the component it references.
 *
 * A registered resource or a DefinesSchema resolves as it does for a declared
 * body, then an enum to its component. An enum reference narrowed to some of
 * its cases lists their values inline, registering nothing.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SchemaReferenceResolver
{
    /** The message for a reference naming a class no component describes */
    private const string UNRESOLVABLE_MESSAGE = 'The schema of [%s] references [%s], which is neither a registered resource, a DefinesSchema nor an enum.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver  $classes
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     */
    public function __construct(

        /** The resolver of the component a resource or DefinesSchema names. */
        private ClassSchemaResolver $classes,

        /** The registry collecting enum classes referenced by a $ref. */
        private EnumSchemaRegistry $enums,
    ) {}

    /**
     * Replace every SchemaReference in the fragment, at any depth, leaving
     * every other value as given.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $schema
     * @param  string  $owner
     * @return array<TKey, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     */
    public function resolve(array $schema, string $owner): array
    {
        return array_map(fn (mixed $node): mixed => match (true) {
            $node instanceof SchemaReference => $this->reference($node, $owner),
            is_array($node)                  => $this->resolve($node, $owner),
            default                          => $node,
        }, $schema);
    }

    /**
     * Resolve the schema of the referenced class.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference  $reference
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     */
    private function reference(SchemaReference $reference, string $owner): array
    {
        $cases = $reference->cases();

        if ($cases !== null) {

            /** @var class-string<\UnitEnum> $enum */
            $enum = $reference->class;

            return $this->narrowed($enum, $cases);
        }

        $schema = $this->classes->schemaFor([$reference->class]);

        if ($schema !== null) {
            return $schema;
        }

        if (!is_a($reference->class, \UnitEnum::class, true)) {
            throw new SchemaReferenceException(sprintf(self::UNRESOLVABLE_MESSAGE, $owner, $reference->class));
        }

        return ['$ref' => $this->enums->reference($reference->class)];
    }

    /**
     * Resolve the schema of an enum narrowed to the given cases: its component
     * when they are every case, else their values inline.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @param  list<\UnitEnum>  $cases
     * @return array<string, mixed>
     */
    private function narrowed(string $enum, array $cases): array
    {
        if (count($cases) === count($enum::cases())) {
            return ['$ref' => $this->enums->reference($enum)];
        }

        return [
            'type' => EnumDocumentation::type($enum),
            'enum' => array_map(static fn (\UnitEnum $case): int|string => $case instanceof \BackedEnum ? $case->value : PureEnumName::of($case), $cases),
        ];
    }
}
