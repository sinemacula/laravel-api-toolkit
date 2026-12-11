<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Declare the inner `data` shape of an action's success response.
 *
 * Each class is a resource or a DefinesSchema, referenced as a component; a
 * list of classes exports as a `oneOf` of those references.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ResponseSchema
{
    /** @var non-empty-list<class-string> The classes describing the inner data shapes of the response. */
    public array $schemas;

    /**
     * Create a new response-schema directive.
     *
     * @param  array<array-key, mixed>|string  $schema
     * @param  bool  $collection
     * @param  bool  $queryable
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        // The class, or list of classes, describing the inner data shape
        array|string $schema,

        /** Whether the data shape is a collection rather than a single item. */
        public bool $collection = false,

        /** Whether a collection of one registered resource reads the query. */
        public bool $queryable = true,
    ) {
        $classes = is_array($schema) ? $schema : [$schema];

        if (!$queryable && !$collection) {
            throw new \InvalidArgumentException('A response schema must be a collection to be read without the query');
        }

        if ($classes === []) {
            throw new \InvalidArgumentException('A response schema must name at least one class');
        }

        foreach ($classes as $class) {
            if (!is_string($class)) {
                throw new \InvalidArgumentException('A response schema must name each class as a string');
            }
        }

        /** @var non-empty-list<class-string> $schemas */
        $schemas = array_values($classes);

        $this->schemas = $schemas;
    }
}
