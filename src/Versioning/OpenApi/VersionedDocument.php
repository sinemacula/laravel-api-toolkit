<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;

/**
 * An OpenAPI document being downgraded to an older API version, before its
 * schemas are pruned to those its operations reach and its examples composed.
 *
 * The declared examples a document carries must still match its schemas once
 * downgraded, so a change updates or removes them; a removed one is generated
 * again from the downgraded schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class VersionedDocument
{
    /** The path prefix under which example components are referenced */
    private const string EXAMPLE_REF_PREFIX = '#/components/examples/';

    /** The path prefix under which schema components are referenced */
    private const string SCHEMA_REF_PREFIX = '#/components/schemas/';

    /** The message for a restored example meeting another under its name */
    private const string RESTORE_CONFLICT_MESSAGE = 'The shared error example [%s] cannot be restored: the response already holds another example under that name.';

    /**
     * Constructor.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<string, list<array{string, string}>>  $operations
     */
    public function __construct(

        /** The document */
        private array $document,

        /** The path and verb of each documented operation, by route name and Controller@action */
        private readonly array $operations,
    ) {}

    /**
     * Reshape the operation, by route name or Controller@action, under every
     * path and verb the document holds it; one it does not hold is left alone.
     *
     * @param  string  $operation
     * @param  \Closure(array<array-key, mixed>): array<array-key, mixed>  $reshape
     * @return void
     */
    public function operation(string $operation, \Closure $reshape): void
    {
        foreach ($this->operations[ltrim($operation, '\\')] ?? [] as [$path, $verb]) {
            $this->document = self::reshapeAt($this->document, ['paths', $path, $verb], $reshape) ?? $this->document;
        }
    }

    /**
     * Reshape the component schema of the given resource.
     *
     * @param  class-string  $resource
     * @param  \Closure(array<array-key, mixed>): array<array-key, mixed>  $reshape
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function schema(string $resource, \Closure $reshape): void
    {
        $this->document = self::reshapeAt($this->document, ['components', 'schemas', SchemaComponentName::fromResource($resource)], $reshape)
            ?? throw new \InvalidArgumentException(sprintf('No component schema documents the resource [%s].', $resource));
    }

    /**
     * Remove the examples declared on the operation's path parameters, request
     * body and success responses, so the export generates them from the
     * downgraded schemas, and restore the shared example of each error it
     * declares its own for.
     *
     * @param  string  $operation
     * @return void
     */
    public function removeExamples(string $operation): void
    {
        $this->operation($operation, static function (array $entry): array {

            if (is_array($entry['parameters'] ?? null)) {
                $entry['parameters'] = self::withoutPathParameterExamples($entry['parameters']);
            }

            if (is_array($entry['requestBody'] ?? null)) {
                $entry['requestBody'] = self::withoutExamples($entry['requestBody']);
            }

            if (is_array($entry['responses'] ?? null)) {
                $entry['responses'] = self::withoutResponseExamples($entry['responses']);
            }

            return $entry;
        });
    }

    /**
     * Return the whole document.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->document;
    }

    /**
     * Replace the whole document.
     *
     * @param  array<array-key, mixed>  $document
     * @return void
     */
    public function replace(array $document): void
    {
        $this->document = $document;
    }

    /**
     * Reshape the object the keys lead to from a node, or return null when they
     * lead to none.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $keys
     * @param  \Closure(array<array-key, mixed>): array<array-key, mixed>  $reshape
     * @return array<array-key, mixed>|null
     */
    private static function reshapeAt(array $node, array $keys, \Closure $reshape): ?array
    {
        $key = array_shift($keys);

        if ($key === null) {
            return $reshape($node);
        }

        $child = is_array($node[$key] ?? null) ? self::reshapeAt($node[$key], $keys, $reshape) : null;

        if ($child === null) {
            return null;
        }

        $node[$key] = $child;

        return $node;
    }

    /**
     * Remove the examples of every path parameter.
     *
     * @param  array<array-key, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    private static function withoutPathParameterExamples(array $parameters): array
    {
        foreach ($parameters as $index => $parameter) {

            if (!is_array($parameter) || ($parameter['in'] ?? null) !== 'path') {
                continue;
            }

            unset($parameter['example'], $parameter['examples']);

            $parameters[$index] = $parameter;
        }

        return $parameters;
    }

    /**
     * Remove the examples of the success responses and restore the shared ones
     * of the error responses.
     *
     * @param  array<array-key, mixed>  $responses
     * @return array<array-key, mixed>
     *
     * @throws \LogicException
     */
    private static function withoutResponseExamples(array $responses): array
    {
        foreach ($responses as $status => $response) {

            if (!is_array($response)) {
                continue;
            }

            $responses[$status] = preg_match('/^2(?:\d\d|XX)$/', (string) $status) === 1
                ? self::withoutExamples($response)
                : self::withSharedErrorExamples($response);
        }

        return $responses;
    }

    /**
     * Point each error example a response carries back at its code's shared
     * example component.
     *
     * @param  array<array-key, mixed>  $response
     * @return array<array-key, mixed>
     *
     * @throws \LogicException
     */
    private static function withSharedErrorExamples(array $response): array
    {
        foreach (is_array($response['content'] ?? null) ? $response['content'] : [] as $type => $media) {

            if (!is_array($media) || !is_array($media['examples'] ?? null)) {
                continue;
            }

            $response['content'][$type]['examples'] = self::sharedErrorExamples($media['examples'], self::schemaReferences($media['schema'] ?? null));
        }

        return $response;
    }

    /**
     * Replace each inline example carrying the code of an envelope the schema
     * references by a reference to the code's shared example, at the position
     * of the first, keeping every other example.
     *
     * @param  array<array-key, mixed>  $examples
     * @param  array<array-key, mixed>  $references
     * @return array<array-key, mixed>
     *
     * @throws \LogicException
     */
    private static function sharedErrorExamples(array $examples, array $references): array
    {
        $restored = [];

        foreach ($examples as $name => $example) {

            $shared = self::sharedName($example, $references);

            if ($shared !== null) {
                [$name, $example] = [$shared, ['$ref' => self::EXAMPLE_REF_PREFIX . $shared]];
            }

            if (array_key_exists($name, $restored) && $restored[$name] !== $example) {
                throw new \LogicException(sprintf(self::RESTORE_CONFLICT_MESSAGE, $name));
            }

            $restored += [$name => $example];
        }

        return $restored;
    }

    /**
     * Name the shared example of the code an inline example carries, null when
     * it carries none or none whose envelope the schema references.
     *
     * @param  mixed  $example
     * @param  array<array-key, mixed>  $references
     * @return string|null
     */
    private static function sharedName(mixed $example, array $references): ?string
    {
        $value = ((array) $example)['value'] ?? null;
        $error = ((array) $value)['error']   ?? null;
        $code  = ((array) $error)['code']    ?? null;
        $name  = is_int($code) ? sprintf(ErrorExampleBuilder::NAME_FORMAT, $code) : null;

        return $name !== null && in_array(self::SCHEMA_REF_PREFIX . $name, $references, true) ? $name : null;
    }

    /**
     * List the references a schema makes, alone or as the options of a oneOf.
     *
     * @param  mixed  $schema
     * @return array<array-key, mixed>
     */
    private static function schemaReferences(mixed $schema): array
    {
        $schema = is_array($schema) ? $schema : [];

        return array_map(
            static fn (mixed $option): mixed => is_array($option) ? $option['$ref'] ?? null : null,
            [$schema, ...is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : []],
        );
    }

    /**
     * Remove the examples of every media type a request body or response
     * carries.
     *
     * @param  array<array-key, mixed>  $owner
     * @return array<array-key, mixed>
     */
    private static function withoutExamples(array $owner): array
    {
        if (!is_array($owner['content'] ?? null)) {
            return $owner;
        }

        foreach ($owner['content'] as $type => $media) {

            if (!is_array($media)) {
                continue;
            }

            unset($media['example'], $media['examples']);

            $owner['content'][$type] = $media;
        }

        return $owner;
    }
}
