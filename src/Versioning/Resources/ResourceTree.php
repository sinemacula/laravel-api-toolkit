<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use SineMacula\ApiToolkit\Http\Resources\PolymorphicResource;

/**
 * Builds the node tree of a serialised resource and serialises it back.
 *
 * Every resource is resolved once, exactly as encoding it would, so a tree no
 * change touches serialises to the same body.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ResourceTree
{
    /**
     * Build the node standing for a resource, or the list of nodes standing for
     * a collection's members, from the data it resolved to.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  array<array-key, mixed>  $resolved
     * @param  \Illuminate\Http\Request  $request
     * @return array<array-key, mixed>|\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode
     *
     * @throws \LogicException
     */
    public static function build(JsonResource $resource, array $resolved, Request $request): array|ResourceNode
    {
        if (!$resource instanceof ResourceCollection) {
            return self::node($resource, $resolved, $request);
        }

        $members = collect($resource->collection)->values()->all();
        $nodes   = [];

        foreach ($resolved as $key => $data) {

            $member = array_shift($members);

            $nodes[$key] = $member instanceof JsonResource && is_array($data) ? self::node($member, $data, $request) : self::walk($data, $request);
        }

        return $nodes;
    }

    /**
     * Serialise every node the value holds, at any depth.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public static function materialise(mixed $value): mixed
    {
        return match (true) {
            $value instanceof ResourceNode => $value->toArray(),
            is_array($value)               => array_map(self::materialise(...), $value),
            default                        => $value,
        };
    }

    /**
     * List every node the value holds, at any depth, each after the nodes it
     * holds.
     *
     * @param  mixed  $value
     * @return list<\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode>
     */
    public static function nodes(mixed $value): array
    {
        if ($value instanceof ResourceNode) {
            return [...self::nodes($value->fields()), $value];
        }

        return is_array($value) ? array_merge(...array_map(self::nodes(...), array_values($value))) : [];
    }

    /**
     * Build the node of a resource from the data it resolved to.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  array<array-key, mixed>  $resolved
     * @param  \Illuminate\Http\Request  $request
     * @return \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode
     *
     * @throws \LogicException
     */
    private static function node(JsonResource $resource, array $resolved, Request $request): ResourceNode
    {
        $schema = $resource instanceof PolymorphicResource ? $resource->resourceClass() ?? $resource::class : $resource::class;

        /** @var array<string, mixed> $fields */
        $fields = self::walk($resolved, $request);

        return ResourceNode::make($schema, $fields);
    }

    /**
     * Replace every resource the value holds with its node, at any depth.
     *
     * @param  mixed  $value
     * @param  \Illuminate\Http\Request  $request
     * @return mixed
     *
     * @throws \LogicException
     */
    private static function walk(mixed $value, Request $request): mixed
    {
        return match (true) {
            $value instanceof JsonResource => self::build($value, $value->resolve($request), $request),
            is_array($value)               => array_map(static fn (mixed $item): mixed => self::walk($item, $request), $value),
            default                        => $value,
        };
    }
}
