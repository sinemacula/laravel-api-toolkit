<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Resources;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;

/**
 * Tests for one serialised resource being downgraded.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceNode::class)]
final class ResourceNodeTest extends TestCase
{
    /**
     * Test that a node keeps its schema and reads its fields, a null field held
     * apart from a missing one.
     *
     * @return void
     */
    public function testNodeReadsItsFieldsKeepingNullApartFromMissing(): void
    {
        $node = ResourceNode::make(UserResource::class, ['name' => 'Ada', 'phone' => null]);

        self::assertSame(UserResource::class, $node->schema());
        self::assertSame(['name' => 'Ada', 'phone' => null], $node->fields());
        self::assertTrue($node->has('phone'));
        self::assertFalse($node->has('email'));
        self::assertNull($node->get('phone', 'missing'));
        self::assertSame('missing', $node->get('email', 'missing'));
        self::assertSame([], ResourceNode::make(UserResource::class)->fields());
    }

    /**
     * Test that setting a field keeps an existing one in its place and adds a
     * new one last.
     *
     * @return void
     */
    public function testSetKeepsAnExistingFieldInPlace(): void
    {
        $node = ResourceNode::make(UserResource::class, ['id' => 1, 'name' => 'Ada']);

        $node->set('id', 2);
        $node->set('email', 'ada@example.com');

        self::assertSame(['id' => 2, 'name' => 'Ada', 'email' => 'ada@example.com'], $node->fields());
    }

    /**
     * Test that a rename keeps the field in its place and in the truncated
     * relations, leaving a missing field alone.
     *
     * @return void
     */
    public function testRenameKeepsThePlaceAndTheTruncatedMention(): void
    {
        $node = ResourceNode::make(UserResource::class, ['id' => 1, 'posts' => [], 'tags' => [], '_truncated' => ['posts', 'tags']]);

        $node->rename('posts', 'articles');
        $node->rename('missing', 'other');
        $node->rename('id', 'id');

        self::assertSame(['id' => 1, 'articles' => [], 'tags' => [], '_truncated' => ['articles', 'tags']], $node->fields());
    }

    /**
     * Test that renaming a field onto one the node holds is refused.
     *
     * @return void
     */
    public function testRenameOntoAHeldFieldIsRefused(): void
    {
        $node = ResourceNode::make(UserResource::class, ['name' => 'Ada', 'full_name' => 'Ada Lovelace']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The [name] field of a [' . UserResource::class . '] node cannot be renamed onto its [full_name] field.');

        $node->rename('name', 'full_name');
    }

    /**
     * Test that removing a field drops its mention among the truncated
     * relations, and the list once empty.
     *
     * @return void
     */
    public function testRemoveDropsTheTruncatedMention(): void
    {
        $node = ResourceNode::make(UserResource::class, ['id' => 1, 'posts' => [], 'tags' => [], '_truncated' => ['posts', 'tags']]);

        $node->remove('posts');

        self::assertSame(['id' => 1, 'tags' => [], '_truncated' => ['tags']], $node->fields());

        $node->remove('tags');
        $node->remove('missing');

        self::assertSame(['id' => 1], $node->fields());
    }

    /**
     * Test that a taken node can be placed elsewhere, keeping its schema.
     *
     * @return void
     */
    public function testTakenNodeCanBePlacedElsewhere(): void
    {
        $post = ResourceNode::make(PostResource::class, ['title' => 'Hello']);
        $user = ResourceNode::make(UserResource::class, ['latest' => $post, 'nested' => ['extra' => []]]);

        $user->set('posts', [$user->take('latest')]);

        self::assertSame(['nested' => ['extra' => []], 'posts' => [$post]], $user->fields());
        self::assertNull($user->take('missing'));
        self::assertSame(['nested' => ['extra' => []], 'posts' => [['title' => 'Hello']]], $user->toArray());
    }

    /**
     * Test that a node placed in a tree cannot be placed again without being
     * taken, so no two fields share it.
     *
     * @return void
     */
    public function testPlacedNodeCannotBePlacedAgain(): void
    {
        $post = ResourceNode::make(PostResource::class);
        $user = ResourceNode::make(UserResource::class, ['posts' => [$post]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A [' . PostResource::class . '] node is already placed in a tree; take() it before placing it again.');

        $user->set('latest', $post);
    }

    /**
     * Test that one node cannot be placed twice at once.
     *
     * @return void
     */
    public function testNodeCannotBePlacedTwiceAtOnce(): void
    {
        $post = ResourceNode::make(PostResource::class);

        $this->expectException(\LogicException::class);

        ResourceNode::make(UserResource::class, ['posts' => [$post, $post]]);
    }

    /**
     * Test that a node cannot be placed under itself or a node it holds.
     *
     * @return void
     */
    public function testNodeCannotBePlacedWithinItself(): void
    {
        $tag  = ResourceNode::make(TagResource::class);
        $post = ResourceNode::make(PostResource::class, ['tags' => [$tag]]);

        foreach ([$post, $tag] as $holder) {
            try {
                $holder->set('loop', $post);
                self::fail('A node was placed within itself.');
            } catch (\LogicException) {
                self::assertFalse($holder->has('loop'));
            }
        }
    }

    /**
     * Test that a refused write leaves the field as it was, its node still
     * placed.
     *
     * @return void
     */
    public function testRefusedWriteLeavesTheFieldAsItWas(): void
    {
        $kept   = ResourceNode::make(PostResource::class);
        $placed = ResourceNode::make(PostResource::class);
        $user   = ResourceNode::make(UserResource::class, ['latest' => $kept, 'posts' => [$placed]]);

        try {
            $user->set('latest', $placed);
            self::fail('A placed node was placed again.');
        } catch (\LogicException) {
            self::assertSame($kept, $user->get('latest'));
        }

        try {
            $user->replace(['latest' => $placed, 'posts' => [$placed]]);
            self::fail('A node was placed twice.');
        } catch (\LogicException) {
            self::assertSame(['latest' => $kept, 'posts' => [$placed]], $user->fields());
        }

        $this->expectException(\LogicException::class);

        ResourceNode::make(UserResource::class, ['latest' => $kept]);
    }

    /**
     * Test that replacing the fields releases the nodes the node held.
     *
     * @return void
     */
    public function testReplaceReleasesTheNodesHeld(): void
    {
        $post = ResourceNode::make(PostResource::class);
        $user = ResourceNode::make(UserResource::class, ['posts' => [$post]]);

        $user->replace(['name' => 'Ada']);

        $other = ResourceNode::make(UserResource::class, ['latest' => $post]);

        self::assertSame(['name' => 'Ada'], $user->fields());
        self::assertSame($post, $other->get('latest'));
    }

    /**
     * Test that a node serialises the nodes it holds at any depth.
     *
     * @return void
     */
    public function testNodeSerialisesTheNodesItHolds(): void
    {
        $tag  = ResourceNode::make(TagResource::class, ['name' => 'php']);
        $post = ResourceNode::make(PostResource::class, ['title' => 'Hello', 'tags' => [$tag]]);

        $post->take('tags');

        $user = ResourceNode::make(UserResource::class, ['name' => 'Ada', 'latest' => $post, 'meta' => ['pinned' => [$tag]]]);

        self::assertSame(['name' => 'Ada', 'latest' => ['title' => 'Hello'], 'meta' => ['pinned' => [['name' => 'php']]]], $user->toArray());
    }
}
