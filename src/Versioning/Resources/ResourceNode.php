<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Resources;

use SineMacula\ApiToolkit\Schema\RelationLimit;

/**
 * One serialised resource being downgraded, keeping the schema that produced it
 * wherever a change moves it.
 *
 * A field holds a scalar, an array, a nested node or a list of nodes. A node
 * belongs to one parent at most, so a node moved elsewhere is taken first.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ResourceNode
{
    /** @var self|null The node whose field holds this one */
    private ?self $parent = null;

    /** @var array<string, mixed> The fields, in their serialised order */
    private array $fields = [];

    /**
     * Constructor.
     *
     * @param  class-string  $schema
     */
    private function __construct(

        /** The resource class that produced the node */
        private readonly string $schema,
    ) {}

    /**
     * Create a node of the given resource with the given fields.
     *
     * @param  class-string  $schema
     * @param  array<string, mixed>  $fields
     * @return self
     *
     * @throws \LogicException
     */
    public static function make(string $schema, array $fields = []): self
    {
        $node = new self($schema);

        $node->replace($fields);

        return $node;
    }

    /**
     * Return the resource class that produced the node.
     *
     * @return class-string
     */
    public function schema(): string
    {
        return $this->schema;
    }

    /**
     * Return the fields.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * Determine whether the node holds the given field, null or not.
     *
     * @param  string  $name
     * @return bool
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->fields);
    }

    /**
     * Return the value of the given field.
     *
     * @param  string  $name
     * @param  mixed  $default
     * @return mixed
     */
    public function get(string $name, mixed $default = null): mixed
    {
        return $this->has($name) ? $this->fields[$name] : $default;
    }

    /**
     * Set the value of the given field, keeping its place when it exists.
     *
     * @param  string  $name
     * @param  mixed  $value
     * @return void
     *
     * @throws \LogicException
     */
    public function set(string $name, mixed $value): void
    {
        $this->exchange($this->fields[$name] ?? null, $value);

        $this->fields[$name] = $value;
    }

    /**
     * Remove the given field, and its mention among the truncated relations.
     *
     * @param  string  $name
     * @return void
     */
    public function remove(string $name): void
    {
        if (!$this->has($name)) {
            return;
        }

        $this->release($this->fields[$name]);

        unset($this->fields[$name]);

        $this->retruncate($name, null);
    }

    /**
     * Remove the given field and return its value, so it can be placed
     * elsewhere.
     *
     * @param  string  $name
     * @return mixed
     */
    public function take(string $name): mixed
    {
        $value = $this->get($name);

        $this->remove($name);

        return $value;
    }

    /**
     * Rename the given field in its place, and among the truncated relations.
     *
     * @param  string  $from
     * @param  string  $to
     * @return void
     *
     * @throws \LogicException
     */
    public function rename(string $from, string $to): void
    {
        if (!$this->has($from) || $from === $to) {
            return;
        }

        if ($this->has($to)) {
            throw new \LogicException(sprintf('The [%s] field of a [%s] node cannot be renamed onto its [%s] field.', $from, $this->schema, $to));
        }

        $fields = [];

        foreach ($this->fields as $name => $value) {
            $fields[$name === $from ? $to : $name] = $value;
        }

        $this->fields = $fields;

        $this->retruncate($from, $to);
    }

    /**
     * Replace every field.
     *
     * @param  array<string, mixed>  $fields
     * @return void
     *
     * @throws \LogicException
     */
    public function replace(array $fields): void
    {
        $this->exchange($this->fields, $fields);

        $this->fields = $fields;
    }

    /**
     * Serialise the node and every node it holds.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        /** @var array<string, mixed> */
        return ResourceTree::materialise($this->fields);
    }

    /**
     * Detach the nodes the previous value holds and attach those the new one
     * holds, keeping the previous ones attached when the new ones are refused.
     *
     * @param  mixed  $previous
     * @param  mixed  $value
     * @return void
     *
     * @throws \LogicException
     */
    private function exchange(mixed $previous, mixed $value): void
    {
        $this->release($previous);

        try {
            $this->adopt($value);
        } catch (\LogicException $exception) {
            $this->adopt($previous);

            throw $exception;
        }
    }

    /**
     * Attach every node the value holds to this one, refusing a node that
     * belongs elsewhere, appears twice or would hold this one.
     *
     * @param  mixed  $value
     * @return void
     *
     * @throws \LogicException
     */
    private function adopt(mixed $value): void
    {
        $nodes = self::childrenIn($value);
        $seen  = [];

        foreach ($nodes as $node) {

            if ($node->parent !== null || in_array($node, $seen, true) || $node->holds($this)) {
                throw new \LogicException(sprintf('A [%s] node is already placed in a tree; take() it before placing it again.', $node->schema));
            }

            $seen[] = $node;
        }

        foreach ($nodes as $node) {
            $node->parent = $this;
        }
    }

    /**
     * Detach every node the value holds.
     *
     * @param  mixed  $value
     * @return void
     */
    private function release(mixed $value): void
    {
        foreach (self::childrenIn($value) as $node) {
            $node->parent = null;
        }
    }

    /**
     * Determine whether the given node is this one or one of its descendants.
     *
     * @param  self  $node
     * @return bool
     */
    private function holds(self $node): bool
    {
        for ($current = $node; $current !== null; $current = $current->parent) {
            if ($current === $this) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rename a field among the truncated relations, or drop it for null.
     *
     * @param  string  $from
     * @param  string|null  $to
     * @return void
     */
    private function retruncate(string $from, ?string $to): void
    {
        $truncated = $this->fields[RelationLimit::TRUNCATED_KEY] ?? null;

        if (!is_array($truncated) || !in_array($from, $truncated, true)) {
            return;
        }

        $truncated = array_values(array_filter(
            array_map(static fn (mixed $name): mixed => $name === $from ? $to : $name, $truncated),
            static fn (mixed $name): bool => $name !== null,
        ));

        if ($truncated === []) {
            unset($this->fields[RelationLimit::TRUNCATED_KEY]);

            return;
        }

        $this->fields[RelationLimit::TRUNCATED_KEY] = $truncated;
    }

    /**
     * List the nodes the value holds directly or through arrays, not those
     * nested in them.
     *
     * @param  mixed  $value
     * @return list<self>
     */
    private static function childrenIn(mixed $value): array
    {
        if ($value instanceof self) {
            return [$value];
        }

        return is_array($value) ? array_merge(...array_map(self::childrenIn(...), array_values($value))) : [];
    }
}
