<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Http\Resources\Json\JsonResource;
use SineMacula\ApiToolkit\Contracts\ApiResourceInterface;
use SineMacula\ApiToolkit\OpenApi\Builder\ResourceSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\DiscriminatorBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;

/**
 * Resolves the schema of a body declared by class: a registered resource or a
 * DefinesSchema becomes a component reference, and several a `oneOf`.
 *
 * All or nothing: one indescribable class resolves the whole body to null. Each
 * DefinesSchema member is registered for export as a component.
 *
 * @phpstan-type Member array{
 *     node: array<string, mixed>,
 *     reference: string,
 *     defined: class-string<\SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema>|null,
 * }
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ClassSchemaResolver
{
    /** The path prefix under which component schemas are referenced */
    private const string SCHEMA_REF_PREFIX = '#/components/schemas/';

    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\DiscriminatorBuilder */
    private DiscriminatorBuilder $discriminator;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry  $definedSchemas
     */
    public function __construct(

        /** The metadata catalogue naming the registered resources. */
        private MetadataCatalogue $catalogue,

        /** The registry collecting DefinesSchema classes referenced by a $ref. */
        private DefinedSchemaRegistry $definedSchemas,
    ) {
        $this->discriminator = new DiscriminatorBuilder;
    }

    /**
     * Resolve the schema node for the classes, a `oneOf` of references for
     * several shapes, discriminated when the members allow it.
     *
     * @param  non-empty-list<string>  $classes
     * @return array<string, mixed>|null
     */
    public function schemaFor(array $classes): ?array
    {
        $members = [];

        foreach ($classes as $class) {
            $member = $this->member($class);

            if ($member === null) {
                return null;
            }

            if (self::holds($members, $member['node'])) {
                continue;
            }

            $members[$class] = $member;
        }

        foreach (array_filter(array_column($members, 'defined'), is_string(...)) as $defined) {
            $this->definedSchemas->register($defined);
        }

        return count($members) === 1 ? ['$ref' => reset($members)['reference']] : $this->union($members);
    }

    /**
     * Determine whether every class is describable and one names a
     * DefinesSchema shape, which takes declared examples.
     *
     * A class that is also a registered resource is described as the resource.
     *
     * @param  list<string>  $classes
     * @return bool
     */
    public function describesShape(array $classes): bool
    {
        $shape = false;

        foreach ($classes as $class) {

            $member = $this->member($class);

            if ($member === null) {
                return false;
            }

            $shape = $shape || $member['defined'] !== null;
        }

        return $shape;
    }

    /**
     * Determine whether the class is a resource whose component schema is
     * built, so a reference never dangles.
     *
     * @param  string  $class
     * @return bool
     *
     * @phpstan-assert-if-true class-string<\Illuminate\Http\Resources\Json\JsonResource> $class
     */
    public function isRegisteredResource(string $class): bool
    {
        return is_subclass_of($class, JsonResource::class)
            && array_key_exists($class, $this->catalogue->getResourceModels());
    }

    /**
     * Resolve the schema node and component reference of the named class.
     *
     * @param  string  $class
     * @return Member|null
     */
    private function member(string $class): ?array
    {
        if ($this->isRegisteredResource($class)) {
            $reference = self::SCHEMA_REF_PREFIX . SchemaComponentName::fromResource($class);

            return ['node' => ['$ref' => $reference], 'reference' => $reference, 'defined' => null];
        }

        if (is_subclass_of($class, DefinesSchema::class)) {
            return [
                'node'      => $class::schema(),
                'reference' => self::SCHEMA_REF_PREFIX . SchemaComponentName::fromClass($class),
                'defined'   => $class,
            ];
        }

        return null;
    }

    /**
     * Determine whether a member already resolved has the given node.
     *
     * @param  array<string, Member>  $members
     * @param  array<string, mixed>  $node
     * @return bool
     */
    private static function holds(array $members, array $node): bool
    {
        foreach ($members as $member) {
            if (self::isEqual($member['node'], $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether two schema values are identical, two references being
     * equal when they name the same class and accept the same cases.
     *
     * @param  mixed  $left
     * @param  mixed  $right
     * @return bool
     */
    private static function isEqual(mixed $left, mixed $right): bool
    {
        if ($left instanceof SchemaReference && $right instanceof SchemaReference) {
            return $left->class === $right->class && $left->cases() === $right->cases();
        }

        if (!is_array($left) || !is_array($right) || array_keys($left) !== array_keys($right)) {
            return $left === $right;
        }

        return array_filter($left, static fn (mixed $value, int|string $key): bool => !self::isEqual($value, $right[$key]), ARRAY_FILTER_USE_BOTH) === [];
    }

    /**
     * Build the `oneOf` of the member references, discriminated when the
     * members allow it.
     *
     * @param  array<string, Member>  $members
     * @return array<string, mixed>
     */
    private function union(array $members): array
    {
        $alternatives = [];

        foreach ($members as $class => $member) {
            $alternatives[$member['reference']] = $this->pins($class, $member);
        }

        $union = [
            'oneOf' => array_map(static fn (string $reference): array => ['$ref' => $reference], array_keys($alternatives)),
        ];

        $discriminator = $this->discriminator->build($alternatives);

        if ($discriminator !== null) {
            $union['discriminator'] = $discriminator;
        }

        return $union;
    }

    /**
     * Resolve the discriminator pins of a member: a resource pins its type, a
     * DefinesSchema the required string constants of its schema.
     *
     * @param  string  $class
     * @param  Member  $member
     * @return array<string, string>
     */
    private function pins(string $class, array $member): array
    {
        if ($member['defined'] !== null) {
            return $this->discriminator->pinnedValues($member['node']);
        }

        return is_a($class, ApiResourceInterface::class, true)
            ? [ResourceSchemaBuilder::TYPE_PROPERTY => $class::getResourceType()]
            : [];
    }
}
