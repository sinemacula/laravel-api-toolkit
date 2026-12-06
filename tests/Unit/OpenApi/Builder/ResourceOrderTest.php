<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Builder\ResourceOrder;

/**
 * Tests for the ResourceOrder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceOrder::class)]
final class ResourceOrderTest extends TestCase
{
    /**
     * Test that an item path follows its collection, whatever lies between.
     *
     * @return void
     */
    public function testItemPathFollowsItsCollection(): void
    {
        self::assertSame(['/users', '/users/{user}', '/posts', '/tags'], self::order(['/users', '/posts', '/tags', '/users/{user}']));
    }

    /**
     * Test that an item path registered before its collection moves after it,
     * the collection keeping its place.
     *
     * @return void
     */
    public function testItemPathRegisteredBeforeItsCollectionFollowsIt(): void
    {
        self::assertSame(['/posts', '/users', '/users/{user}'], self::order(['/users/{user}', '/posts', '/users']));
    }

    /**
     * Test that every item path of one collection follows it in document order.
     *
     * @return void
     */
    public function testEveryItemPathOfACollectionFollowsItInDocumentOrder(): void
    {
        self::assertSame(['/users', '/users/{id}', '/users/{user}'], self::order(['/users/{id}', '/users', '/users/{user}']));
    }

    /**
     * Test that a whole resource tree reads together, each path followed by its
     * own subtree before its next sibling.
     *
     * @return void
     */
    public function testResourceTreeFollowsItsCollection(): void
    {
        self::assertSame(
            ['/tags', '/users', '/users/{user}', '/users/{user}/posts', '/users/{user}/posts/{post}', '/users/{user}/roles'],
            self::order(['/users/{user}/posts/{post}', '/tags', '/users/{user}/posts', '/users/{user}', '/users', '/users/{user}/roles']),
        );
    }

    /**
     * Test that a path under an item, registered before the item, moves after
     * it.
     *
     * @return void
     */
    public function testSubPathRegisteredBeforeItsItemFollowsIt(): void
    {
        self::assertSame(
            ['/users', '/users/{user}', '/users/{user}/posts', '/tags'],
            self::order(['/users', '/users/{user}/posts', '/tags', '/users/{user}']),
        );
    }

    /**
     * Test that the paths under one item follow it in document order.
     *
     * @return void
     */
    public function testPathsUnderAnItemFollowItInDocumentOrder(): void
    {
        self::assertSame(
            ['/users', '/users/{user}', '/users/{user}/roles', '/users/{user}/avatar', '/users/{user}/posts'],
            self::order(['/users/{user}/roles', '/users', '/users/{user}/avatar', '/users/{user}', '/users/{user}/posts']),
        );
    }

    /**
     * Test that a path whose parent is undocumented keeps its place, the paths
     * under it following it.
     *
     * @return void
     */
    public function testPathUnderAnUndocumentedItemKeepsItsPlace(): void
    {
        self::assertSame(
            ['/users', '/tags', '/users/{user}/posts', '/users/{user}/posts/{post}'],
            self::order(['/users', '/users/{user}/posts/{post}', '/tags', '/users/{user}/posts']),
        );
    }

    /**
     * Test that an item path under a parameter directly under the root follows
     * it, the root alone never being a collection.
     *
     * @return void
     */
    public function testItemPathFollowsARootParameter(): void
    {
        self::assertSame(['/tags', '/{tenant}', '/{tenant}/{user}'], self::order(['/{tenant}/{user}', '/tags', '/{tenant}']));
    }

    /**
     * Test that an item path under a prefix follows its prefixed collection.
     *
     * @return void
     */
    public function testPrefixedItemPathFollowsItsPrefixedCollection(): void
    {
        self::assertSame(['/api/posts', '/api/users', '/api/users/{user}'], self::order(['/api/users/{user}', '/api/posts', '/api/users']));
    }

    /**
     * Provide paths whose first path nests under none of the others.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function unnestedPaths(): iterable
    {
        yield 'undocumented collection' => [['/orphans/{orphan}', '/tags', '/users']];
        yield 'parameter beside text' => [['/files/{name}.json', '/tags', '/files']];
        yield 'two parameters in one segment' => [['/files/{name}.{ext}', '/tags', '/files']];
        yield 'text before a parameter' => [['/files/v{version}', '/tags', '/files']];
        yield 'parameter under the root' => [['/{locale}', '/tags', '/']];
        yield 'path under a root parameter' => [['/{tenant}/users', '/tags', '/{tenant}']];
        yield 'collection under another prefix' => [['/api/users/{user}', '/tags', '/users']];
        yield 'static path under a collection' => [['/users/search', '/tags', '/users']];
    }

    /**
     * Test that a path nesting under no documented path keeps its place.
     *
     * @param  list<string>  $paths
     * @return void
     */
    #[DataProvider('unnestedPaths')]
    public function testPathNestingUnderNoDocumentedPathKeepsItsPlace(array $paths): void
    {
        self::assertSame($paths, self::order($paths));
    }

    /**
     * Test that each path's operations follow the method order, any other key
     * after them in document order, every value kept.
     *
     * @return void
     */
    public function testOperationsFollowTheMethodOrder(): void
    {
        $ordered = (new ResourceOrder)->apply([
            '/users'        => ['delete' => ['d'], 'patch' => ['pa'], 'trace' => ['t'], 'put' => ['pu'], 'post' => ['po'], 'get' => ['g']],
            '/users/{user}' => ['patch' => ['pa'], 'put' => ['pu']],
            '/tags'         => ['head' => ['h'], 'trace' => ['t'], 'parameters' => ['p'], 'get' => ['g']],
        ]);

        self::assertSame([
            '/users'        => ['get' => ['g'], 'post' => ['po'], 'put' => ['pu'], 'patch' => ['pa'], 'delete' => ['d'], 'trace' => ['t']],
            '/users/{user}' => ['put' => ['pu'], 'patch' => ['pa']],
            '/tags'         => ['get' => ['g'], 'head' => ['h'], 'trace' => ['t'], 'parameters' => ['p']],
        ], $ordered);
    }

    /**
     * Test that a key that is not a path keeps its place and contents, and a
     * path holding no operations is moved as it is.
     *
     * @return void
     */
    public function testNonPathKeysAreLeftAlone(): void
    {
        $ordered = (new ResourceOrder)->apply([
            'x-meta'        => ['delete' => 1, 'get' => 2],
            '/users/{user}' => 'unchanged',
            7               => ['delete' => 7, 'get' => 8],
            'x-meta/{id}'   => ['delete' => 3, 'get' => 4],
            '/users'        => ['delete' => 5, 'get' => 6],
        ]);

        self::assertSame([
            'x-meta'        => ['delete' => 1, 'get' => 2],
            7               => ['delete' => 7, 'get' => 8],
            'x-meta/{id}'   => ['delete' => 3, 'get' => 4],
            '/users'        => ['get' => 6, 'delete' => 5],
            '/users/{user}' => 'unchanged',
        ], $ordered);
    }

    /**
     * Order the given paths, each holding no operations, by resource.
     *
     * @param  list<string>  $paths
     * @return list<array-key>
     */
    private static function order(array $paths): array
    {
        return array_keys((new ResourceOrder)->apply(array_fill_keys($paths, [])));
    }
}
