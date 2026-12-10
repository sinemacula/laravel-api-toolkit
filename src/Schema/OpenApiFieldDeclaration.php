<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Schema;

/**
 * Fluent carrier for an author-declared OpenAPI field contract.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class OpenApiFieldDeclaration
{
    /** @var list<string> The JSON Schema types a field or item may declare */
    private const array TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    /** @var string|null Declared JSON Schema type or enum class */
    private ?string $type = null;

    /** @var string|null Declared JSON Schema format */
    private ?string $format = null;

    /** @var bool Whether the field admits null */
    private bool $nullable = false;

    /** @var array<int, scalar>|null Declared enumerated values */
    private ?array $enum = null;

    /** @var list<mixed>|null Declared example values, null until one is declared */
    private ?array $examples = null;

    /** @var string|null Declared description */
    private ?string $description = null;

    /** @var \SineMacula\ApiToolkit\Schema\OpenApiFieldSchema|null Declared schema of each list item */
    private ?OpenApiFieldSchema $items = null;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\Schema\BaseDefinition  $parent
     */
    public function __construct(

        /** The owning definition, returned by end() to continue chaining */
        private readonly BaseDefinition $parent,
    ) {}

    /**
     * Declare the field's type: a JSON Schema type, or an enum referenced by
     * its component.
     *
     * @param  string  $type
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public function type(string $type): self
    {
        if (!enum_exists($type) && !in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('A type must be a JSON Schema type or an enum, "%s" given', $type));
        }

        $this->type = $type;

        return $this;
    }

    /**
     * Declare the field's JSON Schema format.
     *
     * @param  string  $format
     * @return self
     */
    public function format(string $format): self
    {
        $this->format = $format;

        return $this;
    }

    /**
     * Declare whether the field admits null.
     *
     * @param  bool  $nullable
     * @return self
     */
    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * Declare the field's enumerated set of permitted values.
     *
     * @param  array<int, scalar>  $values
     * @return self
     */
    public function enum(array $values): self
    {
        $this->enum = $values;

        return $this;
    }

    /**
     * Declare the schema of each item of a list field, which makes the field an
     * array: a JSON Schema type with an optional format, or an enum referenced
     * by its component.
     *
     * @param  string  $type
     * @param  string|null  $format
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public function items(string $type, ?string $format = null): self
    {
        $this->items = match (true) {
            enum_exists($type) && $format === null => new OpenApiFieldSchema(enumClass: $type),
            enum_exists($type)                     => throw new \InvalidArgumentException('An enum item takes no format'),
            in_array($type, self::TYPES, true)     => new OpenApiFieldSchema(type: $type, format: $format),
            default                                => throw new \InvalidArgumentException(sprintf('An item type must be a JSON Schema type or an enum, "%s" given', $type)),
        };

        return $this;
    }

    /**
     * Declare an example value for the field.
     *
     * Without a type, format, enum or nullability, the field keeps its inferred
     * schema and the example is laid over it.
     *
     * @param  mixed  $example
     * @return self
     */
    public function example(mixed $example): self
    {
        $this->examples = [$example];

        return $this;
    }

    /**
     * Declare a human-readable description for the field.
     *
     * @param  string  $description
     * @return self
     */
    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * Return to the owning definition to continue the schema chain.
     *
     * @return \SineMacula\ApiToolkit\Schema\BaseDefinition
     */
    public function end(): BaseDefinition
    {
        return $this->parent;
    }

    /**
     * Freeze the declared values into an immutable resolved schema.
     *
     * @return \SineMacula\ApiToolkit\Schema\OpenApiFieldSchema
     *
     * @throws \LogicException
     */
    public function toSchema(): OpenApiFieldSchema
    {
        $type = $this->type ?? ($this->items === null ? null : 'array');

        if ($this->items !== null && $type !== 'array') {
            throw new \LogicException('A field declaring items must be an array');
        }

        if ($this->enum !== null && $type === 'array') {
            throw new \LogicException('enum() describes a single value; declare an array field\'s items with items()');
        }

        if ($type !== null && enum_exists($type)) {
            return $this->enumTypeSchema($type);
        }

        return new OpenApiFieldSchema(
            type       : $type,
            format     : $this->format,
            nullable   : $this->nullable,
            enum       : $this->enum,
            examples   : $this->examples,
            description: $this->description,
            items      : $this->items,
        );
    }

    /**
     * Freeze a declared enum type into a schema referencing its component.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return \SineMacula\ApiToolkit\Schema\OpenApiFieldSchema
     *
     * @throws \LogicException
     */
    private function enumTypeSchema(string $enum): OpenApiFieldSchema
    {
        if ($this->format !== null) {
            throw new \LogicException('An enum type takes no format');
        }

        if ($this->enum !== null) {
            throw new \LogicException('An enum type takes no enum() values, its component lists them');
        }

        return new OpenApiFieldSchema(
            nullable   : $this->nullable,
            examples   : $this->examples,
            description: $this->description,
            enumClass  : $enum,
        );
    }
}
