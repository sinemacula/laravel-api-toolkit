<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

/**
 * Orders a paths object by resource.
 *
 * A path nests under its parent, the path less its last segment, when the
 * parent is documented, is not the root, and either path is an item, its last
 * segment wholly a parameter: /users/{user} nests under /users, and
 * /users/{user}/posts under /users/{user}. Each path is followed by those
 * nesting under it, in document order; every other path keeps its place. Each
 * path's operations are ordered by method, any other key following in document
 * order.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ResourceOrder
{
    /** The methods in the order their operations are listed */
    private const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /** A path split into its parent and its last segment */
    private const string SEGMENTS = '#^(/.+)/([^/]+)$#';

    /** A segment that is wholly a parameter */
    private const string PARAMETER = '#^\{[^{}]+\}$#';

    /**
     * Order the given paths object by resource.
     *
     * @param  array<array-key, mixed>  $paths
     * @return array<array-key, mixed>
     */
    public function apply(array $paths): array
    {
        $roots    = [];
        $children = [];

        foreach (array_keys($paths) as $key) {

            $parent = is_string($key) ? self::parentOf($key, $paths) : null;

            if ($parent === null) {
                $roots[] = $key;
            } else {
                $children[$parent][] = $key;
            }
        }

        $ordered = [];

        foreach ($roots as $root) {
            foreach (self::subtree($root, $children) as $key) {
                $ordered[$key] = self::orderOperations($key, $paths[$key]);
            }
        }

        return $ordered;
    }

    /**
     * List the given key followed, depth first, by the paths nesting under it.
     *
     * @param  array-key  $key
     * @param  array<string, list<string>>  $children
     * @return list<array-key>
     */
    private static function subtree(int|string $key, array $children): array
    {
        $keys = [$key];

        foreach ($children[$key] ?? [] as $child) {
            array_push($keys, ...self::subtree($child, $children));
        }

        return $keys;
    }

    /**
     * Return the documented path the given key nests under, if any.
     *
     * @param  string  $key
     * @param  array<array-key, mixed>  $paths
     * @return string|null
     */
    private static function parentOf(string $key, array $paths): ?string
    {
        if (preg_match(self::SEGMENTS, $key, $matches) !== 1 || !array_key_exists($matches[1], $paths)) {
            return null;
        }

        return self::isParameter($matches[2]) || self::isItem($matches[1]) ? $matches[1] : null;
    }

    /**
     * Determine whether the given path is an item, its last segment wholly a
     * parameter under a path other than the root.
     *
     * @param  string  $path
     * @return bool
     */
    private static function isItem(string $path): bool
    {
        return preg_match(self::SEGMENTS, $path, $matches) === 1 && self::isParameter($matches[2]);
    }

    /**
     * Determine whether the given segment is wholly a parameter.
     *
     * @param  string  $segment
     * @return bool
     */
    private static function isParameter(string $segment): bool
    {
        return preg_match(self::PARAMETER, $segment) === 1;
    }

    /**
     * Order the operations of the given path item by method, leaving any other
     * key's value as it is.
     *
     * @param  array-key  $key
     * @param  mixed  $item
     * @return mixed
     */
    private static function orderOperations(int|string $key, mixed $item): mixed
    {
        if (!is_array($item) || !is_string($key) || !str_starts_with($key, '/')) {
            return $item;
        }

        return array_replace(array_intersect_key(array_flip(self::METHODS), $item), $item);
    }
}
