<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Translates a Laravel validation rules array into a JSON-Schema object.
 *
 * A field holding a child the validator refuses to find missing is itself
 * required.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RulesToSchemaTranslator
{
    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser  $normaliser
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder  $builder
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\PresenceConstraintBuilder  $presence
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldPresence  $fields
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DistinctItems  $distinct
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemas  $ruleSchemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RequiredArrayKeys  $requiredKeys
     */
    public function __construct(

        /** The normaliser flattening a rule definition into tokens. */
        private RuleNormaliser $normaliser,

        /** The builder turning a field's tokens into a schema fragment. */
        private FieldSchemaBuilder $builder,

        /** The builder adding an object's confirmation and presence rules. */
        private PresenceConstraintBuilder $presence = new PresenceConstraintBuilder,

        /** The reader of how a field's rules govern its presence. */
        private FieldPresence $fields = new FieldPresence,

        /** The reader of whether a list's item rules make its items unique. */
        private DistinctItems $distinct = new DistinctItems,

        /** The merger of the schemas a field's rule objects describe. */
        private RuleSchemas $ruleSchemas = new RuleSchemas,

        /** The reader of the keys an array field's rules require. */
        private RequiredArrayKeys $requiredKeys = new RequiredArrayKeys,
    ) {}

    /**
     * Translate a Laravel rules array into a JSON-Schema object fragment.
     *
     * @param  array<array-key, mixed>  $rules
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    public function translate(array $rules, string $owner): array
    {
        $normalised = [];

        foreach ($rules as $field => $definition) {
            $normalised[(string) $field] = $this->normaliser->normalise($definition);
        }

        $schema = $this->buildNode($this->withInheritedExclusion($normalised), '', $owner)['schema'];
        $schema = $schema === false ? [] : $schema;

        $this->ruleSchemas->assertPlaced($schema, $normalised, $owner);

        return $schema;
    }

    /**
     * Build the schema node for a path subtree, folding in any children.
     *
     * @param  array<array-key, list<string>>  $map
     * @param  string  $path
     * @param  string  $owner
     * @return array{schema: array<string, mixed>|false, required: bool}
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function buildNode(array $map, string $path, string $owner): array
    {
        $tokens = $map[''] ?? [];
        $field  = $this->builder->build($tokens);
        $leaf   = $this->ruleSchemas->merge($field['schema'], $tokens, $path, $owner);

        if ($leaf === false) {
            return $field;
        }

        $demands = $this->demandingChildren($map, $path);
        $schema  = $this->shapeNode($leaf, $this->groupChildren($map), $path, $tokens, $demands, $owner);

        return $demands === []
            ? ['schema' => $schema, 'required' => $field['required']]
            : ['schema' => $this->withoutNull($schema), 'required' => true];
    }

    /**
     * Shape a node's own schema by its children.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, array<array-key, list<string>>>  $grouped
     * @param  string  $path
     * @param  list<string>  $tokens
     * @param  array<array-key, bool>  $demands
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function shapeNode(array $schema, array $grouped, string $path, array $tokens, array $demands, string $owner): array
    {
        $isArray  = in_array('array', (array) ($schema['type'] ?? []), true);
        $isObject = $this->requiredKeys->hasNamedKey($tokens);

        if ($isArray && !$isObject) {
            $grouped = $this->withoutIndices($grouped, $this->allowedKeys($tokens) ?? []);
        }

        $enclosed = $isObject || in_array(true, $demands, true);

        $schema = match (true) {
            isset($grouped['*'])            => $this->arrayNode($schema, $grouped['*'], $path, $tokens, $owner),
            in_array('list', $tokens, true) => $schema,
            $isArray                        => $this->keyedArrayNode($schema, $grouped, $path, $tokens, $enclosed, $owner),
            $grouped !== []                 => $this->objectNode($schema, $grouped, $path, $tokens, $enclosed, $owner),
            default                         => $schema,
        };

        return $this->requiredKeys->apply($isObject ? $this->withPropertyCounts($schema) : $schema, $tokens);
    }

    /**
     * Collect the children whose fields demand the node be sent, flagged when
     * it must also be an object.
     *
     * Fields beneath a wildcard are skipped, as a missing list has no elements.
     *
     * @param  array<array-key, list<string>>  $map
     * @param  string  $path
     * @return array<array-key, bool>
     */
    private function demandingChildren(array $map, string $path): array
    {
        $demands = [];

        foreach ($map as $key => $tokens) {
            $segments = explode('.', (string) $key);

            if ($key === '' || in_array('*', $segments, true) || !$this->fields->demandsAncestor($tokens, $path)) {
                continue;
            }

            $named = (string) (int) $segments[0] !== $segments[0] && $this->fields->demandsNamedKey($tokens, $path);

            $demands[$segments[0]] = ($demands[$segments[0]] ?? false) || $named;
        }

        return $demands;
    }

    /**
     * Mark every field beneath an excludable one as excludable too.
     *
     * The validator skips fields beneath an excluded one, wildcards included.
     *
     * @param  array<array-key, list<string>>  $map
     * @return array<array-key, list<string>>
     */
    private function withInheritedExclusion(array $map): array
    {
        $excludable = array_keys(array_filter($map, $this->fields->isExcludable(...)));

        foreach ($map as $key => $tokens) {
            if (!$this->isWithinAny(explode('.', (string) $key), $excludable)) {
                continue;
            }

            $map[$key] = [...$tokens, 'exclude'];
        }

        return $map;
    }

    /**
     * Determine whether a path lies at or beneath any of the given paths.
     *
     * @param  list<string>  $path
     * @param  list<array-key>  $ancestors
     * @return bool
     */
    private function isWithinAny(array $path, array $ancestors): bool
    {
        foreach ($ancestors as $ancestor) {
            if ($this->isWithin($path, explode('.', (string) $ancestor))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a path lies at or beneath an ancestor path.
     *
     * @param  list<string>  $path
     * @param  list<string>  $ancestor
     * @return bool
     */
    private function isWithin(array $path, array $ancestor): bool
    {
        if (count($path) < count($ancestor)) {
            return false;
        }

        foreach ($ancestor as $depth => $segment) {
            if ($segment !== $path[$depth] && $path[$depth] !== '*') {
                return false;
            }
        }

        return true;
    }

    /**
     * Remove null from a schema's types.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function withoutNull(array $schema): array
    {
        if (!is_array($schema['type'] ?? null)) {
            return $schema;
        }

        $types = array_values(array_filter($schema['type'], static fn (mixed $type): bool => $type !== 'null'));

        $schema['type'] = count($types) === 1 ? $types[0] : $types;

        return $schema;
    }

    /**
     * Group a path map's children by their leading segment.
     *
     * @param  array<array-key, list<string>>  $map
     * @return array<array-key, array<array-key, list<string>>>
     */
    private function groupChildren(array $map): array
    {
        $grouped = [];

        foreach ($map as $path => $tokens) {
            if ($path === '') {
                continue;
            }

            [$segment, $rest] = $this->splitFirst((string) $path);

            $grouped[$segment][$rest] = $tokens;
        }

        return $grouped;
    }

    /**
     * Drop the children an array field keys by a list index its `array:` rule
     * does not name.
     *
     * They constrain one element, so keeping them would document a list as an
     * object.
     *
     * @param  array<array-key, array<array-key, list<string>>>  $grouped
     * @param  list<string>  $keys
     * @return array<array-key, array<array-key, list<string>>>
     */
    private function withoutIndices(array $grouped, array $keys): array
    {
        return array_filter($grouped, static fn (int|string $key): bool => is_string($key) || in_array((string) $key, $keys, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Split a dotted path into its leading segment and the remainder.
     *
     * @param  string  $path
     * @return array{0: string, 1: string}
     */
    private function splitFirst(string $path): array
    {
        $position = strpos($path, '.');

        if ($position === false) {
            return [$path, ''];
        }

        return [substr($path, 0, $position), substr($path, $position + 1)];
    }

    /**
     * Join a child segment onto its parent's dotted path.
     *
     * @param  string  $path
     * @param  string  $segment
     * @return string
     */
    private function childPath(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }

    /**
     * Fold the grouped children into an object schema's properties.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, array<array-key, list<string>>>  $grouped
     * @param  string  $path
     * @param  list<string>  $tokens
     * @param  bool  $enclosed
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function objectNode(array $schema, array $grouped, string $path, array $tokens, bool $enclosed, string $owner): array
    {
        $properties = [];
        $required   = [];
        $children   = [];

        foreach ($grouped as $segment => $childMap) {
            $name  = (string) $segment;
            $child = $this->buildNode($childMap, $this->childPath($path, $name), $owner);

            $properties[$name] = $child['schema'];
            $children[$name]   = $childMap[''] ?? [];

            if (!$child['required']) {
                continue;
            }

            $required[] = $name;
        }

        $schema['type']       = $this->fields->acceptsNull($tokens) ? ['object', 'null'] : 'object';
        $schema['properties'] = $properties;

        if ($required !== []) {
            $schema['required'] = $required;
        } elseif (!$enclosed && $this->fields->rejectsEmpty($tokens)) {
            $schema['minProperties'] = max($schema['minProperties'] ?? 0, 1);
        }

        return $this->presence->build($schema, $path, $children);
    }

    /**
     * Build an array field as an object or a list: of the keys its children
     * name, else of any keys holding what its list items hold.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, array<array-key, list<string>>>  $grouped
     * @param  string  $path
     * @param  list<string>  $tokens
     * @param  bool  $enclosed
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function keyedArrayNode(array $schema, array $grouped, string $path, array $tokens, bool $enclosed, string $owner): array
    {
        $keys = $this->allowedKeys($tokens);

        if ($grouped === [] && $keys === null) {
            $object = $this->withPropertyCounts($schema);

            $object['type'] = ['object', ...(array) $schema['type']];

            return isset($schema['items']) ? [...$object, 'additionalProperties' => $schema['items']] : $object;
        }

        $object = $this->objectNode($schema, $grouped + array_fill_keys($keys ?? [], []), $path, $tokens, $enclosed, $owner);
        $object = $this->withPropertyCounts($keys === null ? $object : $this->restrictKeys($object, $keys));

        if ($enclosed) {
            unset($object['items'], $object['minItems'], $object['maxItems'], $object['uniqueItems']);

            return $object;
        }

        $object['type'] = ['object', ...(array) $schema['type']];

        if ($keys !== null) {
            $object['maxItems'] = min($object['maxItems'] ?? PHP_INT_MAX, $this->listLength($keys));
        }

        return $object;
    }

    /**
     * Bound an array field's object form by its size rules.
     *
     * The validator counts an object's keys as it counts a list's elements.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function withPropertyCounts(array $object): array
    {
        foreach (['minItems' => 'minProperties', 'maxItems' => 'maxProperties'] as $items => $properties) {
            if (!isset($object[$items])) {
                continue;
            }

            $object[$properties] = $object[$items];
        }

        return $object;
    }

    /**
     * Read the keys an `array:` rule restricts the field to.
     *
     * @param  list<string>  $tokens
     * @return list<string>|null
     */
    private function allowedKeys(array $tokens): ?array
    {
        foreach ($tokens as $token) {
            if (str_starts_with($token, 'array:')) {
                return array_map(static fn (?string $key): string => (string) $key, str_getcsv(substr($token, 6), ',', '"', '\\'));
            }
        }

        return null;
    }

    /**
     * Restrict an object to the allowed keys.
     *
     * @param  array<string, mixed>  $object
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function restrictKeys(array $object, array $keys): array
    {
        /** @var array<array-key, mixed> $properties */
        $properties = $object['properties'];

        foreach (array_keys($properties) as $name) {
            if (in_array((string) $name, $keys, true)) {
                continue;
            }

            $properties[$name] = false;
        }

        $object['properties']           = $properties;
        $object['additionalProperties'] = false;

        return $object;
    }

    /**
     * Count the leading list indices the allowed keys name.
     *
     * @param  list<string>  $keys
     * @return int
     */
    private function listLength(array $keys): int
    {
        $length = 0;

        while (in_array((string) $length, $keys, true)) {
            $length++;
        }

        return $length;
    }

    /**
     * Fold the `field.*` subtree into an array schema's items node.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, list<string>>  $starMap
     * @param  string  $path
     * @param  list<string>  $tokens
     * @param  string  $owner
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    private function arrayNode(array $schema, array $starMap, string $path, array $tokens, string $owner): array
    {
        $own   = $schema['items'] ?? null;
        $items = $this->buildNode($starMap, $this->childPath($path, '*'), $owner)['schema'];

        $schema['type']  = $this->fields->acceptsNull($tokens) ? ['array', 'null'] : 'array';
        $schema['items'] = match (true) {
            !is_array($own) => $items,
            $items === []   => $own,
            default         => ['allOf' => [$own, $items]],
        };

        if ($this->distinct->areUnique($starMap[''] ?? [], $items)) {
            $schema['uniqueItems'] = true;
        }

        return $schema;
    }
}
