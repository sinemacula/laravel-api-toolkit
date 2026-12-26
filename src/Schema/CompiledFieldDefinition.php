<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Schema;

use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Enums\SearchStrategy;

/**
 * Typed representation of a single compiled field definition.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class CompiledFieldDefinition
{
    /**
     * Create a new compiled field definition.
     *
     * @param  mixed  $accessor
     * @param  mixed  $compute
     * @param  string|null  $relation
     * @param  string|null  $resource
     * @param  array<int, string>|null  $fields
     * @param  (\Closure(\Illuminate\Contracts\Database\Eloquent\Builder): void)|null  $constraint
     * @param  array<int, string>  $extras
     * @param  array<int, string>  $needs
     * @param  array<int, callable(mixed, mixed): bool>  $guards
     * @param  array<int, callable(mixed, mixed): mixed>  $transformers
     * @param  \SineMacula\ApiToolkit\Schema\OpenApiFieldSchema|null  $openApi
     * @param  string|null  $filterable
     * @param  \SineMacula\ApiToolkit\Enums\Capability|null  $filterCapability
     * @param  string|null  $sortable
     * @param  string|null  $indexedBy
     * @param  string|null  $unindexedReason
     * @param  string|null  $searchable
     * @param  \SineMacula\ApiToolkit\Enums\SearchStrategy|null  $searchStrategy
     * @param  int|null  $limit
     * @param  array<int, callable(mixed): bool>  $callerGuards
     * @param  string|null  $sortThroughReason
     * @param  array<int, string>  $pivot
     * @param  \SineMacula\ApiToolkit\Schema\BatchLoad|null  $batch
     */
    public function __construct(

        /** Path or callable for value access */
        public mixed $accessor,

        /** Method name or callable for computed values */
        public mixed $compute,

        /** The Eloquent relation name */
        public ?string $relation,

        /** The child resource class for relation wrapping */
        public ?string $resource,

        /** Explicit child field list for the relation */
        public ?array $fields,

        /** Optional query constraint for eager loading */
        public ?\Closure $constraint,

        /** Additional eager-load paths */
        public array $extras,

        /** Declared base-table column reads for this field */
        public array $needs,

        /** Row guard closures that control visibility */
        public array $guards,

        /** Value transformer closures */
        public array $transformers,

        /** Declared OpenAPI contract for this field; read by the exporter */
        public ?OpenApiFieldSchema $openApi = null,

        /** Column this field declares filterable, or null when undeclared */
        public ?string $filterable = null,

        /** Capability the filterable column was declared with */
        public ?Capability $filterCapability = null,

        /** Column this field declares sortable, or null when undeclared */
        public ?string $sortable = null,

        /** Index the author names as backing the sortable column */
        public ?string $indexedBy = null,

        /** Reason the sortable column is deliberately left unindexed */
        public ?string $unindexedReason = null,

        /** Column this field declares searchable, or null when undeclared */
        public ?string $searchable = null,

        /** Match strategy the searchable column was declared with */
        public ?SearchStrategy $searchStrategy = null,

        /** Most related records rendered per parent, or null when undeclared */
        public ?int $limit = null,

        /** Caller guard closures that control visibility */
        public array $callerGuards = [],

        /** Why an order through the relation may run unindexed; null when not sortable */
        public ?string $sortThroughReason = null,

        /** Pivot columns rendered on each child of the relation */
        public array $pivot = [],

        /** How the field's values load for many models at once, or null when they do not */
        public ?BatchLoad $batch = null,
    ) {}
}
