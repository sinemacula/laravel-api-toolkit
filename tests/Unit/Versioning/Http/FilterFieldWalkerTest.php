<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Versioning\Http\FilterFieldWalker;
use Tests\TestCase;

/**
 * Tests for the walker renaming the names of a filter document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(FilterFieldWalker::class)]
final class FilterFieldWalkerTest extends TestCase
{
    /** @var array<string, string> The renames every walk applies */
    private const array RENAMES = ['full_name' => 'name', 'articles' => 'posts', 'comments' => 'replies'];

    /** @var list<array{string, array<array-key, mixed>, bool}> The names the walk was asked about */
    private array $asked = [];

    /**
     * Test that every field and relation the grammar names is renamed, each
     * asked about with the relations above it, while conditions and scope
     * arguments are left as sent.
     *
     * @return void
     */
    public function testNamesAreRenamedWhereverTheGrammarPlacesThem(): void
    {
        $walked = $this->walk([
            'full_name' => ['$in' => ['Ada']],
            '$and'      => [['full_name' => 'Ada'], ['articles' => ['title' => 'Notes']]],
            '$or'       => [['$has' => 'articles']],
            '$has'      => ['articles' => ['comments' => ['body' => 'Hi']], 'comments' => ['$gt' => 1]],
            '$hasnt'    => ['articles', 'comments'],
            '$scope'    => ['named' => ['full_name' => 'Ada']],
            'articles'  => ['$has' => ['comments' => ['body' => 'Hi']]],
        ]);

        self::assertSame([
            'name'   => ['$in' => ['Ada']],
            '$and'   => [['name' => 'Ada'], ['posts' => ['title' => 'Notes']]],
            '$or'    => [['$has' => 'posts']],
            '$has'   => ['posts' => ['replies' => ['body' => 'Hi']], 'replies' => ['$gt' => 1]],
            '$hasnt' => ['posts', 'replies'],
            '$scope' => ['named' => ['full_name' => 'Ada']],
            'posts'  => ['$has' => ['replies' => ['body' => 'Hi']]],
        ], $walked);

        self::assertSame([
            ['full_name', [], false],
            ['articles', [], true],
            ['full_name', [], false],
            ['articles', [], true],
            ['title', ['articles'], false],
            ['articles', [], true],
            ['articles', [], true],
            ['comments', [], true],
            ['comments', ['articles'], true],
            ['body', ['articles', 'comments'], false],
            ['articles', [], true],
            ['comments', [], true],
            ['comments', ['articles'], true],
            ['body', ['articles', 'comments'], false],
        ], $this->asked);
    }

    /**
     * Provide the values a key may carry, with whether they make it name a
     * relation.
     *
     * @return iterable<string, array{mixed, bool}>
     */
    public static function valueProvider(): iterable
    {
        yield 'a scalar' => ['Ada', false];
        yield 'null' => [null, false];
        yield 'a list' => [['Ada', 'Grace'], false];
        yield 'conditions' => [['$gt' => 1, '$lt' => 5], false];
        yield 'an empty document' => [[], true];
        yield 'a field' => [['title' => 'Notes'], true];
        yield 'a group' => [['$or' => [['title' => 'Notes']]], true];
        yield 'an existence check' => [['$has' => 'tags'], true];
        yield 'a scope' => [['$scope' => 'published'], true];
        yield 'a field beside a condition' => [['$eq' => 1, 'title' => 'Notes'], true];
        yield 'a sparse index' => [[1 => 'Notes'], true];
    }

    /**
     * Test that a key names a relation only when its value is a document of
     * filters rather than a value or a document of conditions.
     *
     * @param  mixed  $value
     * @param  bool  $isRelation
     * @return void
     */
    #[DataProvider('valueProvider')]
    public function testValueDecidesWhetherAKeyNamesARelation(mixed $value, bool $isRelation): void
    {
        $this->walk(['subject' => $value]);

        self::assertSame(['subject', [], $isRelation], $this->asked[0]);
    }

    /**
     * Provide documents renaming a key onto a name its level already holds,
     * with the refused path, key and the key it meets.
     *
     * @return iterable<string, array{array<array-key, mixed>, string, string, string}>
     */
    public static function collisionProvider(): iterable
    {
        yield 'renamed first' => [['full_name' => 'Ada', 'name' => 'Grace'], 'filters.name', 'name', 'full_name'];
        yield 'renamed last' => [['name' => 'Grace', 'full_name' => 'Ada'], 'filters.full_name', 'full_name', 'name'];
        yield 'in a group' => [['$and' => [['full_name' => 'Ada', 'name' => 'Grace']]], 'filters.$and.0.name', 'name', 'full_name'];
        yield 'in a relation' => [['articles' => ['full_name' => 'Ada', 'name' => 'Grace']], 'filters.articles.name', 'name', 'full_name'];
        yield 'in an existence check' => [['$has' => ['articles' => [], 'posts' => []]], 'filters.$has.posts', 'posts', 'articles'];
        yield 'in an existence check\'s relation' => [['$has' => ['articles' => ['full_name' => 'Ada', 'name' => 'Grace']]], 'filters.$has.articles.name', 'name', 'full_name'];
    }

    /**
     * Test that renaming a key onto a name its level already holds is refused
     * at the key as the request names it.
     *
     * @param  array<array-key, mixed>  $document
     * @param  string  $path
     * @param  string  $key
     * @param  string  $other
     * @return void
     */
    #[DataProvider('collisionProvider')]
    public function testRenameOntoAHeldNameIsRefused(array $document, string $path, string $key, string $other): void
    {
        try {
            $this->walk($document);

            self::fail('The rename was not refused.');
        } catch (UpgradeRejectedException $exception) {
            self::assertSame([$path => [sprintf('The "%s" key cannot be sent together with "%s".', $key, $other)]], $exception->errors());
        }
    }

    /**
     * Test that two names swapped at one level do not collide.
     *
     * @return void
     */
    public function testSwappedNamesDoNotCollide(): void
    {
        $walked = (new FilterFieldWalker(static fn (string $name): string => ['a' => 'b', 'b' => 'a'][$name]))->walk(['a' => 1, 'b' => 2]);

        self::assertSame(['b' => 1, 'a' => 2], $walked);
    }

    /**
     * Provide documents whose malformed parts the parser refuses, which the
     * walk leaves as sent.
     *
     * @return iterable<string, array{array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function malformedProvider(): iterable
    {
        yield 'a group that is no list' => [['$and' => ['full_name' => 'Ada']], ['$and' => ['full_name' => 'Ada']]];
        yield 'a group member that is no document' => [['$or' => ['full_name']], ['$or' => ['full_name']]];
        yield 'an existence check of a number' => [['$has' => 5], ['$has' => 5]];
        yield 'an existence check naming a number' => [['$has' => [5]], ['$has' => [5]]];
        yield 'an existence check of an operator' => [['$has' => ['$or' => 'articles']], ['$has' => ['$or' => 'articles']]];
        yield 'a relation of a value' => [['$has' => ['articles' => 'Ada']], ['$has' => ['posts' => 'Ada']]];
        yield 'an unnamed key' => [['full_name', 'articles'], ['full_name', 'articles']];
        yield 'an unknown operator' => [['$near' => ['full_name' => 'Ada']], ['$near' => ['full_name' => 'Ada']]];
    }

    /**
     * Test that the malformed parts of a document are left for the parser to
     * refuse.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $expected
     * @return void
     */
    #[DataProvider('malformedProvider')]
    public function testMalformedPartsAreLeftAsSent(array $document, array $expected): void
    {
        self::assertSame($expected, $this->walk($document));
    }

    /**
     * Walk the document, recording each name asked about.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    private function walk(array $document): array
    {
        $rename = function (string $name, array $relations, bool $isRelation): string {
            $this->asked[] = [$name, $relations, $isRelation];

            return self::RENAMES[$name] ?? $name;
        };

        return (new FilterFieldWalker($rename))->walk($document);
    }
}
