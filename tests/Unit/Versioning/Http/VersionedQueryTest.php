<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Http;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Versioning\Http\VersionedQuery;
use Tests\TestCase;

/**
 * Tests for the query parameters of a request being upgraded.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionedQuery::class)]
final class VersionedQueryTest extends TestCase
{
    /**
     * Test that the fields and aggregates of a type read as the parser splits
     * them, and write back beside the other types.
     *
     * @return void
     */
    public function testFieldsAndAggregatesReadAndWriteByType(): void
    {
        $request = new Request(['fields' => ['users' => 'id, full_name', 'posts' => 'title'], 'aggregates' => ['users' => 'articles_count']]);
        $query   = new VersionedQuery($request);

        self::assertSame(['id', 'full_name'], $query->fields('users'));
        self::assertSame(['articles_count'], $query->aggregates('users'));

        $query->setFields('users', ['id', 'name']);
        $query->setAggregates('users', ['posts_count', 'comments_count']);

        self::assertSame(['fields' => ['users' => 'id,name', 'posts' => 'title'], 'aggregates' => ['users' => 'posts_count,comments_count']], $request->query->all());
    }

    /**
     * Provide fields parameters naming no list for the users type.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unlistedFieldsProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'another type' => [['fields' => ['posts' => 'title']]];
        yield 'emptied to null' => [['fields' => ['users' => null]]];
        yield 'not keyed by type' => [['fields' => 'name']];
        yield 'nested' => [['fields' => ['users' => ['name']]]];
    }

    /**
     * Test that a type the fields parameter lists nothing for reads as absent.
     *
     * @param  array<string, mixed>  $parameters
     * @return void
     */
    #[DataProvider('unlistedFieldsProvider')]
    public function testUnlistedFieldsReadAsAbsent(array $parameters): void
    {
        self::assertNull((new VersionedQuery(new Request($parameters)))->fields('users'));
    }

    /**
     * Test that writing a type's fields onto a parameter not keyed by type
     * replaces it.
     *
     * @return void
     */
    public function testFieldsWriteReplacesAnUnkeyedParameter(): void
    {
        $request = new Request(['fields' => 'name']);

        (new VersionedQuery($request))->setFields('users', ['name']);

        self::assertSame(['fields' => ['users' => 'name']], $request->query->all());
    }

    /**
     * Test that the order reads each key with its direction as sent, the
     * parser's default ascending, skipping empty entries.
     *
     * @return void
     */
    public function testOrderReadsEachKeyWithItsDirection(): void
    {
        $query = new VersionedQuery(new Request(['order' => ' full_name : DESC ,,created_at,id:asc:nulls']));

        self::assertSame(['full_name' => 'DESC', 'created_at' => 'asc', 'id' => 'asc:nulls'], $query->order());
    }

    /**
     * Provide order parameters the parser refuses or that are absent.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableOrderProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'repeated key' => [['order' => 'full_name,full_name:desc']];
        yield 'not a string' => [['order' => ['full_name']]];
    }

    /**
     * Test that an order the parser would refuse, or none, reads as absent.
     *
     * @param  array<string, mixed>  $parameters
     * @return void
     */
    #[DataProvider('unreadableOrderProvider')]
    public function testUnreadableOrderReadsAsAbsent(array $parameters): void
    {
        self::assertNull((new VersionedQuery(new Request($parameters)))->order());
    }

    /**
     * Test that an order writes each key with its direction.
     *
     * @return void
     */
    public function testOrderWritesEachKeyWithItsDirection(): void
    {
        $request = new Request;

        (new VersionedQuery($request))->setOrder(['name' => 'desc', 'created_at' => 'asc']);

        self::assertSame(['order' => 'name:desc,created_at:asc'], $request->query->all());
    }

    /**
     * Test that renaming an order key keeps its position and direction.
     *
     * @return void
     */
    public function testOrderRenameKeepsPositionAndDirection(): void
    {
        $request = new Request(['order' => 'id,full_name:desc,created_at']);

        (new VersionedQuery($request))->renameOrder('full_name', 'name');

        self::assertSame(['order' => 'id:asc,name:desc,created_at:asc'], $request->query->all());
    }

    /**
     * Test that a numeric order key is renamed in place, not the first key.
     *
     * @return void
     */
    public function testNumericOrderKeyIsRenamedInPlace(): void
    {
        $request = new Request(['order' => 'id,2024:desc']);

        (new VersionedQuery($request))->renameOrder('2024', 'year');

        self::assertSame(['order' => 'id:asc,year:desc'], $request->query->all());
    }

    /**
     * Provide orders a rename leaves as sent.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unrenamedOrderProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'not naming the key' => [['order' => 'id:desc']];
        yield 'repeating the key' => [['order' => 'full_name,full_name:desc']];
    }

    /**
     * Test that an order not naming the renamed key, or one the parser refuses,
     * is left as sent.
     *
     * @param  array<string, mixed>  $parameters
     * @return void
     */
    #[DataProvider('unrenamedOrderProvider')]
    public function testOrderRenameLeavesAnOrderWithoutTheKey(array $parameters): void
    {
        $request = new Request($parameters);

        (new VersionedQuery($request))->renameOrder('full_name', 'name');

        self::assertSame($parameters, $request->query->all());
    }

    /**
     * Test that renaming an order key onto one the order names is refused.
     *
     * @return void
     */
    public function testOrderRenameOntoANamedKeyIsRefused(): void
    {
        $request = new Request(['order' => 'full_name,name:desc']);

        try {
            (new VersionedQuery($request))->renameOrder('full_name', 'name');

            self::fail('The rename was not refused.');
        } catch (UpgradeRejectedException $exception) {
            self::assertSame(['order.name' => ['The "name" key cannot be sent together with "full_name".']], $exception->errors());
            self::assertSame(['order' => 'full_name,name:desc'], $request->query->all());
        }
    }

    /**
     * Test that the filter document reads decoded.
     *
     * @return void
     */
    public function testFiltersReadDecoded(): void
    {
        $query = new VersionedQuery(new Request(['filters' => '{"full_name":{"$in":["Ada"]}}']));

        self::assertSame(['full_name' => ['$in' => ['Ada']]], $query->filters());
        self::assertSame([], (new VersionedQuery(new Request(['filters' => '{}'])))->filters());
    }

    /**
     * Provide filters parameters the parser refuses or that are absent.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableFiltersProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'invalid JSON' => [['filters' => '{"full_name":']];
        yield 'a list' => [['filters' => '["full_name"]']];
        yield 'a scalar' => [['filters' => '1']];
        yield 'not a string' => [['filters' => ['full_name' => 'Ada']]];
    }

    /**
     * Test that a filter document the parser would refuse reads as absent, and
     * mapping its names leaves it as sent.
     *
     * @param  array<string, mixed>  $parameters
     * @return void
     */
    #[DataProvider('unreadableFiltersProvider')]
    public function testUnreadableFiltersAreLeftAsSent(array $parameters): void
    {
        $request = new Request($parameters);
        $query   = new VersionedQuery($request);

        self::assertNull($query->filters());

        $query->mapFilterFields(static fn (): string => self::fail('A name was mapped.'));

        self::assertSame($parameters, $request->query->all());
    }

    /**
     * Test that the filter document writes as JSON, keeping a float a float.
     *
     * @return void
     */
    public function testFiltersWriteAsJson(): void
    {
        $request = new Request;

        (new VersionedQuery($request))->setFilters(['score' => ['$gt' => 1.0], 'tags' => []]);

        self::assertSame(['filters' => '{"score":{"$gt":1.0},"tags":[]}'], $request->query->all());
    }

    /**
     * Test that mapping the filter names writes the renamed document back.
     *
     * @return void
     */
    public function testMappedFilterNamesAreWrittenBack(): void
    {
        $request = new Request(['filters' => '{"full_name":"Ada","$has":"articles"}']);

        (new VersionedQuery($request))->mapFilterFields(static fn (string $name): string => ['full_name' => 'name', 'articles' => 'posts'][$name] ?? $name);

        self::assertSame(['filters' => '{"name":"Ada","$has":"posts"}'], $request->query->all());
    }

    /**
     * Test that a renamed filter document holding a number too large to encode
     * is left as sent, for the parser to refuse.
     *
     * @return void
     */
    public function testUnencodableFilterDocumentIsLeftAsSent(): void
    {
        $request = new Request(['filters' => '{"full_name":{"$gt":1e400}}']);

        (new VersionedQuery($request))->mapFilterFields(static fn (string $name): string => $name === 'full_name' ? 'name' : $name);

        self::assertSame(['filters' => '{"full_name":{"$gt":1e400}}'], $request->query->all());
    }

    /**
     * Test that a filter document no name of which changes is left byte for
     * byte as sent.
     *
     * @return void
     */
    public function testUnchangedFilterDocumentIsLeftAsSent(): void
    {
        $request = new Request(['filters' => '{ "name" : "Ada" }']);

        (new VersionedQuery($request))->mapFilterFields(static fn (string $name): string => $name);

        self::assertSame(['filters' => '{ "name" : "Ada" }'], $request->query->all());
    }
}
