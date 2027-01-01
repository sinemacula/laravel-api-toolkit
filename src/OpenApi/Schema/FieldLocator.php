<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Finds the node a rules key names in the schema translated from its rules.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class FieldLocator
{
    /**
     * Find the keys leading from the schema to the field a rules key names,
     * null when its rules build no such field.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  string  $key
     * @return list<int|string>|null
     */
    public function locate(array $schema, string $key): ?array
    {
        return $this->path($schema, explode('.', $key));
    }

    /**
     * Read the node a list of keys leads to, null when there is none.
     *
     * @param  mixed  $node
     * @param  list<int|string>  $keys
     * @return mixed
     */
    public function read(mixed $node, array $keys): mixed
    {
        foreach ($keys as $key) {

            if (!is_array($node) || !array_key_exists($key, $node)) {
                return null;
            }

            $node = $node[$key];
        }

        return $node;
    }

    /**
     * Replace the node a list of keys leads to with what the change makes of
     * it.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<int|string>  $keys
     * @param  \Closure(array<array-key, mixed>): array<array-key, mixed>  $change
     * @return array<array-key, mixed>
     */
    public function update(array $node, array $keys, \Closure $change): array
    {
        if ($keys === []) {
            return $change($node);
        }

        $key = array_shift($keys);

        /** @var array<array-key, mixed> $child */
        $child = $node[$key];

        $node[$key] = $this->update($child, $keys, $change);

        return $node;
    }

    /**
     * Find the keys leading from a node to the field the segments name, through
     * the conjuncts an item schema is split into.
     *
     * @param  mixed  $node
     * @param  list<string>  $segments
     * @return list<int|string>|null
     */
    private function path(mixed $node, array $segments): ?array
    {
        if ($segments === []) {
            return [];
        }

        foreach (is_array($node) ? $this->steps($node, $segments) : [] as [$keys, $rest]) {

            $path = $this->path($this->read($node, $keys), $rest);

            if ($path !== null) {
                return [...$keys, ...$path];
            }
        }

        return null;
    }

    /**
     * List the steps a rules key's first segment may take from a node, each
     * with the segments left: into the property, items or values it names, else
     * into a conjunct holding them.
     *
     * @param  array<array-key, mixed>  $node
     * @param  non-empty-list<string>  $segments
     * @return list<array{list<int|string>, list<string>}>
     */
    private function steps(array $node, array $segments): array
    {
        $keys  = $segments[0]              === '*' ? [$this->wildcardKey($node)] : ['properties', $segments[0]];
        $steps = $this->read($node, $keys) === null ? [] : [[$keys, array_slice($segments, 1)]];

        foreach (array_keys(is_array($node['allOf'] ?? null) ? $node['allOf'] : []) as $index) {
            $steps[] = [['allOf', $index], $segments];
        }

        return $steps;
    }

    /**
     * Name the keyword holding what a wildcard describes: the values of an
     * object documented without a list form, else a list's items.
     *
     * @param  array<array-key, mixed>  $node
     * @return string
     */
    private function wildcardKey(array $node): string
    {
        return !isset($node['items']) && is_array($node['additionalProperties'] ?? null) ? 'additionalProperties' : 'items';
    }
}
