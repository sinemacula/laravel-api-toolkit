<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\BatchedFieldSchemaBuilder;
use SineMacula\ApiToolkit\Schema\BatchLoad;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\BatchedUserResource;
use Tests\Fixtures\Resources\PresenceResource;
use Tests\TestCase;

/**
 * Tests for the schemas of batched fields that render through a resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(BatchedFieldSchemaBuilder::class)]
final class BatchedFieldSchemaBuilderTest extends TestCase
{
    /**
     * Test that a resource only a batched field renders is documented without a
     * model, and a mapped one keeps its model.
     *
     * @return void
     */
    public function testListsTheResourcesOnlyABatchedFieldRenders(): void
    {
        $builder = new BatchedFieldSchemaBuilder;

        self::assertSame([
            [BatchedUserResource::class, User::class],
            [PresenceResource::class, \stdClass::class],
        ], $builder->documented([BatchedUserResource::class => [User::class]]));

        self::assertSame([
            [BatchedUserResource::class, User::class],
            [PresenceResource::class, \ArrayObject::class],
        ], $builder->documented([BatchedUserResource::class => [User::class], PresenceResource::class => [\ArrayObject::class, User::class]]));
    }

    /**
     * Test that a property admits the resource, or a list of it, and its empty
     * value.
     *
     * @return void
     */
    public function testAPropertyAdmitsItsEmptyValue(): void
    {
        $builder   = new BatchedFieldSchemaBuilder;
        $loader    = static fn (): array => [];
        $reference = ['$ref' => '#/components/schemas/Presence'];
        $list      = ['type' => 'array', 'items' => $reference];

        self::assertSame(['oneOf' => [$reference, ['type' => 'null']]], $builder->build(new BatchLoad($loader), PresenceResource::class));
        self::assertSame(['anyOf' => [$reference, ['const' => 'none']]], $builder->build(new BatchLoad($loader, empty: 'none'), PresenceResource::class));
        self::assertSame(['anyOf' => [$reference, ['const' => []]]], $builder->build(new BatchLoad($loader, empty: []), PresenceResource::class));
        self::assertSame($list, $builder->build(new BatchLoad($loader, true, null, []), PresenceResource::class));
        self::assertSame(['oneOf' => [$list, ['type' => 'null']]], $builder->build(new BatchLoad($loader, true), PresenceResource::class));
    }
}
