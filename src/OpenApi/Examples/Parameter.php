<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

/**
 * One schema-based parameter a document declares inline or as a component.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class Parameter
{
    /**
     * Constructor.
     *
     * @param  string  $target
     * @param  list<int|string>  $keys
     * @param  array<array-key, mixed>  $parameter
     */
    public function __construct(

        /** The parameter and where it is declared, e.g. "PUT /documents/{document} header parameter If-Match" */
        public string $target,

        /** The keys leading from the document root to the parameter object */
        public array $keys,

        /** The parameter object */
        public array $parameter,
    ) {}

    /**
     * List every parameter of the document's path items and operations, then
     * every parameter component, leaving out references and any parameter
     * missing its name, location or schema.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<self>
     */
    public static function in(array $document): array
    {
        $parameters = [];

        foreach (self::mapAt($document, 'paths') as $path => $item) {

            $parameters = [...$parameters, ...self::declared(['paths', $path], (string) $path, $item)];

            foreach (is_array($item) ? $item : [] as $verb => $operation) {
                $parameters = [...$parameters, ...self::declared(['paths', $path, $verb], strtoupper((string) $verb) . ' ' . $path, $operation)];
            }
        }

        foreach (self::mapAt(self::mapAt($document, 'components'), 'parameters') as $name => $parameter) {

            if (!self::isSchemaBased($parameter)) {
                continue;
            }

            $keys = ['components', 'parameters', $name];

            $parameters[] = new self('#' . array_reduce($keys, SchemaDocument::append(...), ''), $keys, $parameter);
        }

        return $parameters;
    }

    /**
     * Build the JSON pointer of the parameter's schema.
     *
     * @return string
     */
    public function schemaPointer(): string
    {
        return array_reduce([...$this->keys, 'schema'], SchemaDocument::append(...), '');
    }

    /**
     * List the schema-based parameters a path item or operation declares.
     *
     * @param  list<int|string>  $keys
     * @param  string  $owner
     * @param  mixed  $node
     * @return list<self>
     */
    private static function declared(array $keys, string $owner, mixed $node): array
    {
        $parameters = [];

        foreach (self::mapAt($node, 'parameters') as $index => $parameter) {

            if (!self::isSchemaBased($parameter)) {
                continue;
            }

            $parameters[] = new self(sprintf('%s %s parameter %s', $owner, $parameter['in'], $parameter['name']), [...$keys, 'parameters', $index], $parameter);
        }

        return $parameters;
    }

    /**
     * Determine whether a node is a named parameter object carrying a schema.
     *
     * @param  mixed  $node
     * @return bool
     *
     * @phpstan-assert-if-true array{name: string, in: string, schema: array<array-key, mixed>} $node
     */
    private static function isSchemaBased(mixed $node): bool
    {
        return is_array($node)
            && is_string($node['name'] ?? null)
            && is_string($node['in'] ?? null)
            && is_array($node['schema'] ?? null);
    }

    /**
     * Read the array held under a key of a node, empty when either is not one.
     *
     * @param  mixed  $node
     * @param  string  $key
     * @return array<array-key, mixed>
     */
    private static function mapAt(mixed $node, string $key): array
    {
        return is_array($node) && is_array($node[$key] ?? null) ? $node[$key] : [];
    }
}
