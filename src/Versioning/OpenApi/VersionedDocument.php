<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\OpenApi;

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
     * Remove the examples declared on the operation's request body and success
     * responses, so the export generates them from the downgraded schemas.
     *
     * @param  string  $operation
     * @return void
     */
    public function removeExamples(string $operation): void
    {
        $this->operation($operation, static function (array $entry): array {

            if (is_array($entry['requestBody'] ?? null)) {
                $entry['requestBody'] = self::withoutExamples($entry['requestBody']);
            }

            if (!is_array($entry['responses'] ?? null)) {
                return $entry;
            }

            foreach ($entry['responses'] as $status => $response) {

                if (preg_match('/^2(?:\d\d|XX)$/', (string) $status) !== 1 || !is_array($response)) {
                    continue;
                }

                $entry['responses'][$status] = self::withoutExamples($response);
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
