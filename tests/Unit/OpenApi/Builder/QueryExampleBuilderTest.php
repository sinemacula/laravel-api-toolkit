<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\DateFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider;
use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Enums\FilterValueShape;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\FilterSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\QueryExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ScopeSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryRelationDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryScopeDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use SineMacula\ApiToolkit\Query\QueryCostLimits;
use SineMacula\ApiToolkit\Repositories\Concerns\ColumnLiteral;
use SineMacula\ApiToolkit\Schema\Introspection\ColumnDefinition;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Enums\Caseless;
use Tests\Fixtures\Models\Device;
use Tests\Fixtures\Models\Note;
use Tests\Fixtures\Models\Release;
use Tests\Fixtures\Models\Ticket;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the QueryExampleBuilder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(QueryExampleBuilder::class)]
final class QueryExampleBuilderTest extends TestCase
{
    use ValidatesOpenApiDocuments;

    /** @var array<string, \SineMacula\ApiToolkit\Enums\FilterValueShape> The shape each shipped token declares */
    private const array SHAPES = [
        '$eq'       => FilterValueShape::SCALAR,
        '$gt'       => FilterValueShape::SCALAR,
        '$in'       => FilterValueShape::LIST,
        '$between'  => FilterValueShape::BOUNDS,
        '$null'     => FilterValueShape::PRESENCE,
        '$contains' => FilterValueShape::ELEMENTS,
    ];

    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry */
    private EnumSchemaRegistry $enums;

    /**
     * Set up each test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->enums = new EnumSchemaRegistry;
    }

    /**
     * Restore the date serializer.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        (new DateFactory)->serializeUsing(null);

        parent::tearDown();
    }

    /**
     * Test that the filter example names the first column any caller may filter
     * by with a value its models agree on and an operator it can show, passing
     * over every other.
     *
     * @return void
     */
    public function testTheFilterExampleNamesTheFirstColumnAnyCallerMayFilterBy(): void
    {
        $columns = [...$this->unexemplified(), $this->column('email', ['$eq']), $this->column('code', ['$eq'])];

        self::assertSame('{"email":{"$eq":"string"}}', $this->filterOf($columns, ['priority' => 'int8'], relations: $this->organization(), models: [Ticket::class, Note::class]));
    }

    /**
     * Test that no filter example is built where no column can show one.
     *
     * @return void
     */
    public function testNoFilterExampleIsBuiltWhereNoColumnCanShowOne(): void
    {
        self::assertNull($this->filterOf($this->unexemplified(), ['priority' => 'int8'], relations: $this->organization(), models: [Ticket::class, Note::class]));
        self::assertNull($this->filterOf([]));
    }

    /**
     * Provide each declared operand shape with the example it builds.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function operandProvider(): iterable
    {
        yield 'scalar' => ['$eq', '{"id":{"$eq":1}}'];
        yield 'list' => ['$in', '{"id":{"$in":[1]}}'];
        yield 'bounds' => ['$between', '{"id":{"$between":[1,1]}}'];
        yield 'presence' => ['$null', '{"id":{"$null":true}}'];
        yield 'elements' => ['$contains', '{"id":{"$contains":1}}'];
    }

    /**
     * Test that the example operator takes the operand its shape declares.
     *
     * @param  string  $token
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('operandProvider')]
    public function testTheExampleOperatorTakesTheOperandItsShapeDeclares(string $token, string $expected): void
    {
        self::assertSame($expected, $this->filterOf([$this->column('id', [$token])], ['id' => 'int8']));
    }

    /**
     * Test that the example shows the first operator taking a single value over
     * an earlier one taking a list, and the first list otherwise.
     *
     * @return void
     */
    public function testTheExamplePrefersASingleValueOperator(): void
    {
        self::assertSame('{"id":{"$gt":1}}', $this->filterOf([$this->column('id', ['$in', '$gt', '$eq'])], ['id' => 'int8']));
        self::assertSame('{"id":{"$in":[1]}}', $this->filterOf([$this->column('id', ['$in', '$between'])], ['id' => 'int8']));
    }

    /**
     * Test that the example passes over an operator declaring no shape, and the
     * bounds where the item cap refuses two items, though not where no cap is
     * named.
     *
     * @return void
     */
    public function testTheExamplePassesOverAnOperatorItCannotShow(): void
    {
        $column = $this->column('id', ['$custom', '$between', '$in']);

        self::assertSame('{"id":{"$between":[1,1]}}', $this->filterOf([$column], ['id' => 'int8'], [QueryCostLimits::MAX_IN_ITEMS => 2]));
        self::assertSame('{"id":{"$between":[1,1]}}', $this->filterOf([$column], ['id' => 'int8']));
        self::assertSame('{"id":{"$in":[1]}}', $this->filterOf([$column], ['id' => 'int8'], [QueryCostLimits::MAX_IN_ITEMS => 1]));
    }

    /**
     * Test that a column whose list example nests past the parse-depth cap is
     * passed over for the next, and a single value fits two levels.
     *
     * @return void
     */
    public function testTheParseDepthCapPassesOverAnExampleNestedPastIt(): void
    {
        $columns = [$this->column('tags', ['$in']), $this->column('email', ['$eq'])];

        self::assertSame('{"email":{"$eq":"string"}}', $this->filterOf($columns, limits: [QueryCostLimits::MAX_PARSE_DEPTH => 2]));
        self::assertSame('{"tags":{"$in":["string"]}}', $this->filterOf($columns, limits: [QueryCostLimits::MAX_PARSE_DEPTH => 3]));
        self::assertNull($this->filterOf($columns, limits: [QueryCostLimits::MAX_PARSE_DEPTH => 1]));
    }

    /**
     * Test that an example longer than the byte cap is passed over for a
     * shorter one, one exactly at the cap is kept, and disabled caps keep the
     * first.
     *
     * @return void
     */
    public function testTheByteCapPassesOverALongerExample(): void
    {
        $columns = [$this->column('description', ['$eq']), $this->column('id', ['$eq'])];
        $types   = ['id' => 'int8'];

        self::assertSame('{"id":{"$eq":1}}', $this->filterOf($columns, $types, [QueryCostLimits::MAX_BYTES => 16]));
        self::assertNull($this->filterOf($columns, $types, [QueryCostLimits::MAX_BYTES => 15]));
        self::assertSame('{"description":{"$eq":"string"}}', $this->filterOf($columns, $types, [QueryCostLimits::MAX_BYTES => 0, QueryCostLimits::MAX_PARSE_DEPTH => 0]));
    }

    /**
     * Test that no filter or scope example is built under a node cap refusing
     * the two keys each visits.
     *
     * @return void
     */
    public function testTheNodeCapRefusesAnExampleVisitingMoreKeys(): void
    {
        $columns = [$this->column('email', ['$eq'])];
        $scopes  = [new QueryScopeDescriptor('upcoming')];

        self::assertNull($this->filterOf($columns, limits: [QueryCostLimits::MAX_NODES => 1]));
        self::assertNull($this->scopeOf($scopes, [QueryCostLimits::MAX_NODES => 1]));
        self::assertSame('{"email":{"$eq":"string"}}', $this->filterOf($columns, limits: [QueryCostLimits::MAX_NODES => 2]));
        self::assertSame('{"$scope":"upcoming"}', $this->scopeOf($scopes, [QueryCostLimits::MAX_NODES => 2]));
    }

    /**
     * Provide each catalogue type with the example value a filter on it shows.
     *
     * @return iterable<string, array{string|null, mixed}>
     */
    public static function valueProvider(): iterable
    {
        yield 'int8' => ['int8', 1];
        yield 'mysql small integer' => ['smallint', 1];
        yield 'int2' => ['int2', 1];
        yield 'float8' => ['float8', 1.5];
        yield 'float4' => ['float4', 1.5];
        yield 'numeric' => ['numeric', 1.5];
        yield 'boolean' => ['bool', true];
        yield 'date' => ['date', '2025-01-01'];
        yield 'datetime' => ['timestamptz', '2025-01-01T00:00:00Z'];
        yield 'uuid' => ['uuid', '123e4567-e89b-42d3-a456-426614174000'];
        yield 'text' => ['varchar', 'string'];
        yield 'unknown' => [null, 'string'];
    }

    /**
     * Test that the example value is built from the column's storage type and
     * is accepted by the filter document of the same surface.
     *
     * @param  string|null  $type
     * @param  mixed  $expected
     * @return void
     */
    #[DataProvider('valueProvider')]
    public function testTheExampleValueIsBuiltFromTheStorageType(?string $type, mixed $expected): void
    {
        $types   = $type === null ? [] : ['value' => $type];
        $surface = $this->surface([$this->column('value', ['$eq'])]);
        $example = $this->builder($types)->filter($surface);

        self::assertSame(['value' => ['$eq' => $expected]], json_decode((string) $example, true));
        $this->assertFilterAccepts($surface, $types, $example);
    }

    /**
     * Test that a column read on no model, or on a class that is not one, takes
     * a string example.
     *
     * @return void
     */
    public function testAColumnReadOnNoModelTakesAStringExample(): void
    {
        $columns = [$this->column('value', ['$eq'])];

        self::assertSame('{"value":{"$eq":"string"}}', $this->filterOf($columns, ['value' => 'int8'], models: []));
        self::assertSame('{"value":{"$eq":"string"}}', $this->filterOf($columns, ['value' => 'int8'], models: [UserResource::class]));
    }

    /**
     * Test that an enum cast's example value is the first value its component
     * lists, accepted by the filter document of the same surface, and an enum
     * with no case leaves the column without one.
     *
     * @return void
     */
    public function testAnEnumCastsExampleValueIsItsFirstValue(): void
    {
        $status   = $this->surface([$this->column('status', ['$eq'])]);
        $platform = $this->surface([$this->column('platform', ['$eq'])], models: [Device::class, Release::class]);
        $caseless = new class extends Model {
            /**
             * Get the attributes that should be cast.
             *
             * @return array<string, string>
             */
            #[\Override]
            protected function casts(): array
            {
                return ['value' => Caseless::class];
            }
        };

        self::assertSame('{"status":{"$eq":"active"}}', $this->builder()->filter($status));
        self::assertSame('{"platform":{"$eq":"web"}}', $this->builder()->filter($platform));
        self::assertNull($this->filterOf([$this->column('value', ['$eq'])], models: [$caseless::class]));

        $this->assertFilterAccepts($status, [], $this->builder()->filter($status));
        $this->assertFilterAccepts($platform, [], $this->builder()->filter($platform));
    }

    /**
     * Test that a date-time example is the example instant in UTC, in the form
     * the filter accepts, whatever the date serializer or timezone.
     *
     * @return void
     */
    public function testADateTimeExampleIsCanonicalUtc(): void
    {
        $timezone = date_default_timezone_get();

        (new DateFactory)->serializeUsing(static fn (CarbonInterface $date): string => $date->format('Y-m-d\tH:i:sP'));
        date_default_timezone_set('America/New_York');

        try {
            self::assertSame('{"at":{"$eq":"2025-01-01T05:00:00Z"}}', $this->filterOf([$this->column('at', ['$eq'])], ['at' => 'timestamptz']));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    /**
     * Test that the scope example invokes the first scope any caller may invoke
     * by name alone, passing over one taking arguments, even optional ones, and
     * one only some callers may use.
     *
     * @return void
     */
    public function testTheScopeExampleInvokesTheFirstScopeTakingNoArguments(): void
    {
        $skipped = [
            new QueryScopeDescriptor('near', null, ['lat' => true]),
            new QueryScopeDescriptor('between', null, ['from' => false]),
            new QueryScopeDescriptor('archived', conditional: true),
        ];

        self::assertSame('{"$scope":"upcoming"}', $this->scopeOf([...$skipped, new QueryScopeDescriptor('upcoming'), new QueryScopeDescriptor('recent')]));
        self::assertNull($this->scopeOf($skipped));
        self::assertNull($this->scopeOf([]));
    }

    /**
     * Test that a scope example longer than the byte cap is passed over for a
     * shorter one, one exactly at the cap is kept, and none fitting builds
     * none.
     *
     * @return void
     */
    public function testTheByteCapPassesOverALongerScopeExample(): void
    {
        $scopes = [new QueryScopeDescriptor('upcoming'), new QueryScopeDescriptor('recent')];

        self::assertSame('{"$scope":"recent"}', $this->scopeOf($scopes, [QueryCostLimits::MAX_BYTES => 19]));
        self::assertNull($this->scopeOf($scopes, [QueryCostLimits::MAX_BYTES => 18]));
        self::assertSame('{"$scope":"upcoming"}', $this->scopeOf($scopes, [QueryCostLimits::MAX_BYTES => 0, QueryCostLimits::MAX_PARSE_DEPTH => 1]));
    }

    /**
     * Test that the order example names the first two keys any caller may order
     * by, the last descending, passing over a repeated key, a keyword and a key
     * only some callers may use.
     *
     * @return void
     */
    public function testTheOrderExampleNamesTheFirstTwoKeysAnyCallerMayOrderBy(): void
    {
        $surface = $this->surface([
            $this->sortable('relevance'),
            new QueryColumnDescriptor('email', 'email', sortable: true, sortConditional: true),
            new QueryColumnDescriptor('age', 'age', Capability::RANGE, ['$eq']),
            $this->sortable('name'),
            $this->sortable('name'),
            $this->sortable('created_at'),
            $this->sortable('aggregates.posts_count'),
        ]);

        self::assertSame('name,created_at:desc', $this->builder()->order($surface));
        self::assertSame('aggregates.posts_count:desc', $this->builder()->order($this->surface([$this->sortable('aggregates.posts_count')])));
    }

    /**
     * Test that the order example names one key where the order key cap allows
     * one, and two under a greater or disabled cap.
     *
     * @return void
     */
    public function testTheOrderExampleNamesOneKeyWhereTheCapAllowsOne(): void
    {
        $surface = $this->surface([$this->sortable('name'), $this->sortable('created_at'), $this->sortable('id')]);

        self::assertSame('name:desc', $this->builder(limits: [QueryCostLimits::MAX_ORDER_KEYS => 1])->order($surface));
        self::assertSame('name,created_at:desc', $this->builder(limits: [QueryCostLimits::MAX_ORDER_KEYS => 3])->order($surface));
        self::assertSame('name,created_at:desc', $this->builder()->order($surface));
    }

    /**
     * Test that no order example is built where only keywords may be named.
     *
     * @return void
     */
    public function testNoOrderExampleIsBuiltWhereOnlyKeywordsMayBeNamed(): void
    {
        self::assertNull($this->builder()->order($this->surface([$this->sortable('relevance')])));
        self::assertNull($this->builder()->order($this->surface([])));
    }

    /**
     * Build the filter example on a user surface of the given columns.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor>  $columns
     * @param  array<string, string>  $types
     * @param  array<string, int>  $limits
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryRelationDescriptor>  $relations
     * @param  list<class-string>  $models
     * @return string|null
     */
    private function filterOf(array $columns, array $types = [], array $limits = [], array $relations = [], array $models = [User::class]): ?string
    {
        return $this->builder($types, $limits)->filter($this->surface($columns, $relations, models: $models));
    }

    /**
     * Build the scope example on a user surface of the given scopes.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryScopeDescriptor>  $scopes
     * @param  array<string, int>  $limits
     * @return string|null
     */
    private function scopeOf(array $scopes, array $limits = []): ?string
    {
        return $this->builder(limits: $limits)->scope($this->surface([], scopes: $scopes));
    }

    /**
     * List columns no example may filter by: one no filter names, one only some
     * callers may use, one a relation shadows, one whose models disagree on the
     * value, and one answering no operator of a declared shape.
     *
     * @return list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor>
     */
    private function unexemplified(): array
    {
        return [
            new QueryColumnDescriptor('name', 'name', operators: ['$eq'], sortable: true),
            new QueryColumnDescriptor('age', 'age', Capability::RANGE, ['$eq'], filterConditional: true),
            $this->column('organization', ['$eq']),
            $this->column('priority', ['$eq']),
            $this->column('custom', ['$custom']),
        ];
    }

    /**
     * List the relation shadowing the organization column.
     *
     * @return list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryRelationDescriptor>
     */
    private function organization(): array
    {
        return [new QueryRelationDescriptor('organization', OrganizationResource::class)];
    }

    /**
     * Assert that the filter document of the surface accepts the example.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor  $surface
     * @param  array<string, string>  $types
     * @param  string|null  $example
     * @return void
     */
    private function assertFilterAccepts(QuerySurfaceDescriptor $surface, array $types, ?string $example): void
    {
        $catalogue = $this->catalogue([]);
        $catalogue->method('getQuerySurfaces')->willReturn([$surface]);

        $claimed = [];
        $scopes  = new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($this->enums)));
        $filters = (new FilterSchemaBuilder($catalogue, $this->literal($types), $this->enums, $scopes))->build($claimed);
        $schemas = [...$filters, ...(new EnumSchemaBuilder)->build($this->enums->classes())];
        $result  = $this->validateAgainstExported(['components' => ['schemas' => $schemas]], '/components/schemas/UserFilters', json_decode((string) $example));

        self::assertTrue($result->isValid(), $this->formatErrors($result));
    }

    /**
     * Build a surface of the user resource, over the user model unless others
     * are given.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor>  $columns
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryRelationDescriptor>  $relations
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Metadata\QueryScopeDescriptor>  $scopes
     * @param  list<class-string>  $models
     * @return \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor
     */
    private function surface(array $columns, array $relations = [], array $scopes = [], array $models = [User::class]): QuerySurfaceDescriptor
    {
        return new QuerySurfaceDescriptor(UserResource::class, $columns, $relations, $scopes, models: $models);
    }

    /**
     * Build a column every caller may filter by with the given operators.
     *
     * @param  string  $column
     * @param  list<string>  $operators
     * @return \SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor
     */
    private function column(string $column, array $operators): QueryColumnDescriptor
    {
        return new QueryColumnDescriptor($column, $column, Capability::EXACT, $operators);
    }

    /**
     * Build a column every caller may order by.
     *
     * @param  string  $column
     * @return \SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor
     */
    private function sortable(string $column): QueryColumnDescriptor
    {
        return new QueryColumnDescriptor($column, $column, sortable: true);
    }

    /**
     * Build the builder over the given column types and caps.
     *
     * @param  array<string, string>  $types
     * @param  array<string, int>  $limits
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\QueryExampleBuilder
     */
    private function builder(array $types = [], array $limits = []): QueryExampleBuilder
    {
        return new QueryExampleBuilder($this->catalogue($limits), $this->literal($types));
    }

    /**
     * Stub a catalogue reporting the given caps and the shipped token shapes.
     *
     * @param  array<string, int>  $limits
     * @return \PHPUnit\Framework\MockObject\Stub&\SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue
     */
    private function catalogue(array $limits): MetadataCatalogue
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getQueryLimits')->willReturn($limits);
        $catalogue->method('getOperatorShape')->willReturnCallback(static fn (string $token): ?FilterValueShape => self::SHAPES[$token] ?? null);

        return $catalogue;
    }

    /**
     * Build the column literal resolver over the given column types, every
     * model reading the same.
     *
     * @param  array<string, string>  $types
     * @return \SineMacula\ApiToolkit\Repositories\Concerns\ColumnLiteral
     */
    private function literal(array $types): ColumnLiteral
    {
        $introspector = self::createStub(SchemaIntrospectionProvider::class);
        $introspector->method('getColumnDefinitions')->willReturn(array_map(static fn (string $type): ColumnDefinition => new ColumnDefinition('column', $type, false), $types));

        return new ColumnLiteral($introspector);
    }
}
