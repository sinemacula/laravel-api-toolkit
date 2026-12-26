<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources\Batching;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchReach;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Fixtures\Resources\BatchedPostResource;
use Tests\Fixtures\Resources\BatchedUserResource;
use Tests\Fixtures\Resources\NestedBatchUserResource;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\PresenceResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the search for batched fields through a resource's relations.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(BatchReach::class)]
final class BatchReachTest extends TestCase
{
    /**
     * Test that a resource reaches the batched fields it and its relations
     * declare.
     *
     * @return void
     */
    public function testReachesOwnAndRelatedBatchedFields(): void
    {
        self::assertTrue(BatchReach::reaches(BatchedUserResource::class));
        self::assertTrue(BatchReach::reaches(NestedBatchUserResource::class));
    }

    /**
     * Test that a cyclic graph without a batched field, and a class with no
     * schema, reach none.
     *
     * @return void
     */
    public function testReachesNothingWithoutABatchedField(): void
    {
        self::assertFalse(BatchReach::reaches(UserResource::class));
        self::assertFalse(BatchReach::reaches(PresenceResource::class));
        self::assertFalse(BatchReach::reaches(PlainJsonResource::class));
    }

    /**
     * Test that only a relation field leads to its child's batched fields.
     *
     * @return void
     */
    public function testOnlyARelationLeadsToABatchedField(): void
    {
        $users = SchemaCompiler::compile(BatchedUserResource::class)->getFields();
        $posts = SchemaCompiler::compile(BatchedPostResource::class)->getFields();

        self::assertTrue(BatchReach::isReachedThrough($posts['user']));
        self::assertFalse(BatchReach::isReachedThrough($users['presence']));
        self::assertFalse(BatchReach::isReachedThrough($users['name']));
    }
}
