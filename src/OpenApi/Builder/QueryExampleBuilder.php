<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use Illuminate\Database\Eloquent\Model;
use SineMacula\ApiToolkit\Enums\ColumnValueKind;
use SineMacula\ApiToolkit\Enums\FilterValueShape;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDate;
use SineMacula\ApiToolkit\OpenApi\Examples\LiteralValues;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumDocumentation;
use SineMacula\ApiToolkit\Query\QueryCostLimits;
use SineMacula\ApiToolkit\Repositories\Concerns\ColumnLiteral;
use SineMacula\ApiToolkit\Repositories\Criteria\Concerns\OrderApplier;
use SineMacula\ApiToolkit\Support\EnumCast;

/**
 * Builds the example filters and order an index's parameters show, from keys
 * its query surface admits for every caller and values its filter document
 * accepts, within the query cost caps.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class QueryExampleBuilder
{
    /** The form of an example date-time, one the filter pattern accepts whatever the date serializer */
    private const string DATE_TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** The keys an example filter document visits: a field and its operator, or $scope and a scope name */
    private const int NODES = 2;

    /** How an example filter document is encoded and measured */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\Repositories\Concerns\ColumnLiteral  $literal
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\LiteralValues  $literals
     */
    public function __construct(

        /** The catalogue providing the operator shapes and query cost caps. */
        private MetadataCatalogue $catalogue,

        /** The reader of each filtered column's storage type. */
        private ColumnLiteral $literal,

        /** The builder of each example value of a scalar type. */
        private LiteralValues $literals = new LiteralValues,
    ) {}

    /**
     * Encode an example filter document on the surface's first column any
     * caller may filter by, or null where no column's example fits the caps.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor  $surface
     * @return string|null
     */
    public function filter(QuerySurfaceDescriptor $surface): ?string
    {
        $limits   = $this->catalogue->getQueryLimits();
        $shadowed = array_column($surface->relations, 'relation');

        foreach ($surface->columns as $column) {

            $example = $column->capability === null || $column->filterConditional || in_array($column->column, $shadowed, true)
                ? null
                : $this->filterOn($column, $surface->models, $limits);

            if ($example !== null) {
                return $example;
            }
        }

        return null;
    }

    /**
     * Encode an example filter document invoking the surface's first scope any
     * caller may invoke by name alone, or null where none fits the caps.
     *
     * A scope taking only optional arguments is passed over, as its rules may
     * still demand one.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor  $surface
     * @return string|null
     */
    public function scope(QuerySurfaceDescriptor $surface): ?string
    {
        $limits = $this->catalogue->getQueryLimits();

        foreach ($surface->scopes as $scope) {

            $example = $scope->conditional || $scope->arguments !== [] ? null : $this->encodeWithin(['$scope' => $scope->name], $limits);

            if ($example !== null) {
                return $example;
            }
        }

        return null;
    }

    /**
     * Build an example order on the surface's first two keys any caller may
     * order by, the last descending, or null where it has none.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor  $surface
     * @return string|null
     */
    public function order(QuerySurfaceDescriptor $surface): ?string
    {
        $keys = [];

        foreach ($surface->columns as $column) {

            if (!$column->sortable || $column->sortConditional || OrderApplier::isKeyword($column->column)) {
                continue;
            }

            $keys[] = $column->column;
        }

        $most = $this->catalogue->getQueryLimits()[QueryCostLimits::MAX_ORDER_KEYS] ?? 0;
        $keys = array_slice(array_unique($keys), 0, $most === 1 ? 1 : 2);

        return $keys === [] ? null : implode(',', $keys) . ':desc';
    }

    /**
     * Encode an example filter document on the given column, or null where its
     * models disagree on the value, it answers no operator an example can show,
     * or the example exceeds a cap.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor  $column
     * @param  list<class-string>  $models
     * @param  array<string, int>  $limits
     * @return string|null
     */
    private function filterOn(QueryColumnDescriptor $column, array $models, array $limits): ?string
    {
        $value    = $this->value($column->column, $models);
        $operator = $value === null ? null : $this->operator($column->operators, $value, $limits[QueryCostLimits::MAX_IN_ITEMS] ?? 0);

        if ($operator === null) {
            return null;
        }

        // The document nests two levels, three where the operand is a list
        $depth  = is_array(current($operator)) ? 3 : 2;
        $levels = $limits[QueryCostLimits::MAX_PARSE_DEPTH] ?? 0;

        return $levels > 0 && $depth > $levels ? null : $this->encodeWithin([$column->column => $operator], $limits);
    }

    /**
     * Pick the operator an example shows, keyed to its operand: the first
     * taking a single value, else the first taking a list, among those whose
     * shape is declared and the item cap keeps.
     *
     * @param  array<int, string>  $tokens
     * @param  bool|float|int|string  $value
     * @param  int  $items
     * @return array<string, mixed>|null
     */
    private function operator(array $tokens, bool|float|int|string $value, int $items): ?array
    {
        $list = null;

        foreach ($tokens as $token) {

            $shape = $this->catalogue->getOperatorShape($token);

            if ($shape === null || FilterSchemaBuilder::operandOf($shape, [], $items) === null) {
                continue;
            }

            $operand = match ($shape) {
                FilterValueShape::SCALAR, FilterValueShape::ELEMENTS => $value,
                FilterValueShape::PRESENCE                           => true,
                FilterValueShape::LIST                               => [$value],
                FilterValueShape::BOUNDS                             => [$value, $value],
            };

            if (!is_array($operand)) {
                return [$token => $operand];
            }

            $list ??= [$token => $operand];
        }

        return $list;
    }

    /**
     * Encode an example filter document, or null where it exceeds the node or
     * byte cap.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, int>  $limits
     * @return string|null
     */
    private function encodeWithin(array $document, array $limits): ?string
    {
        $nodes = $limits[QueryCostLimits::MAX_NODES] ?? 0;

        if ($nodes > 0 && self::NODES > $nodes) {
            return null;
        }

        $encoded = json_encode($document, self::JSON_FLAGS);
        $bytes   = $limits[QueryCostLimits::MAX_BYTES] ?? 0;

        return $bytes > 0 && strlen($encoded) > $bytes ? null : $encoded;
    }

    /**
     * Build the example value of a column on every model the surface filters,
     * or null where they differ.
     *
     * @param  string  $column
     * @param  list<class-string>  $models
     * @return bool|float|int|string|null
     */
    private function value(string $column, array $models): bool|float|int|string|null
    {
        $values = [];

        foreach ($models as $modelClass) {
            $values[] = is_subclass_of($modelClass, Model::class) ? $this->valueOn(new $modelClass, $column) : $this->literalOf(null);
        }

        $value = $values === [] ? $this->literalOf(null) : $values[0];

        foreach ($values as $other) {
            if ($other !== $value) {
                return null;
            }
        }

        return $value;
    }

    /**
     * Build the example value of a model's column: its enum's first value, else
     * a value of its storage type, a date-time in UTC.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  string  $column
     * @return bool|float|int|string|null
     */
    private function valueOn(Model $model, string $column): bool|float|int|string|null
    {
        $enum = EnumCast::enumOf($model->getCasts()[$column] ?? null);

        if ($enum !== null) {
            return EnumDocumentation::cases($enum)[0]['value'] ?? null;
        }

        $type = $this->literal->typeOf($model, $column);

        return ColumnValueKind::of($type) === ColumnValueKind::DATETIME
            ? ExampleDate::date()->utc()->format(self::DATE_TIME_FORMAT)
            : $this->literalOf($type);
    }

    /**
     * Build the literal a value of the catalogue type exemplifies, a string
     * where the type is unknown.
     *
     * @param  string|null  $type
     * @return bool|float|int|string
     */
    private function literalOf(?string $type): bool|float|int|string
    {
        $schema = FilterSchemaBuilder::storedValueOf($type);

        /** @var bool|float|int|string */
        return $this->literals->scalar(is_string($schema['type']) ? $schema['type'] : 'string', $schema);
    }
}
