<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Tests\Fixtures\OpenApi\PendingSignInShape;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\Resources\UserResource;

/**
 * Tests for the ResponseSchema attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResponseSchema::class)]
final class ResponseSchemaTest extends TestCase
{
    /**
     * Test that a directive naming only its schema describes a single item.
     *
     * @return void
     */
    public function testDescribesASingleItemUnlessToldOtherwise(): void
    {
        $directive = new ResponseSchema(UserResource::class);

        self::assertSame([UserResource::class], $directive->schemas);
        self::assertFalse($directive->collection);
    }

    /**
     * Test that the collection flag is carried when it is given.
     *
     * @return void
     */
    public function testCarriesTheCollectionFlag(): void
    {
        self::assertTrue((new ResponseSchema(UserResource::class, true))->collection);
    }

    /**
     * Test that a single item and a collection are read through the query
     * unless a collection is told otherwise.
     *
     * @return void
     */
    public function testIsQueryableUnlessACollectionIsToldOtherwise(): void
    {
        self::assertTrue((new ResponseSchema(UserResource::class))->queryable);
        self::assertTrue((new ResponseSchema(UserResource::class, collection: true))->queryable);
        self::assertFalse((new ResponseSchema(UserResource::class, collection: true, queryable: false))->queryable);
    }

    /**
     * Test that a single item is refused when told not to read the query.
     *
     * @return void
     */
    public function testRejectsASingleItemReadWithoutTheQuery(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A response schema must be a collection to be read without the query');

        new ResponseSchema(UserResource::class, queryable: false);
    }

    /**
     * Test that a list of classes keeps its declared order.
     *
     * @return void
     */
    public function testKeepsAListOfClassesInDeclaredOrder(): void
    {
        $directive = new ResponseSchema([SignedInShape::class, PendingSignInShape::class]);

        self::assertSame([SignedInShape::class, PendingSignInShape::class], $directive->schemas);
    }

    /**
     * Test that a keyed array of classes is re-indexed into a list.
     *
     * @return void
     */
    public function testReindexesAKeyedArrayOfClasses(): void
    {
        $directive = new ResponseSchema(['signed' => SignedInShape::class, 'pending' => PendingSignInShape::class]);

        self::assertSame([SignedInShape::class, PendingSignInShape::class], $directive->schemas);
    }

    /**
     * Test that an empty list of classes is rejected.
     *
     * @return void
     */
    public function testRejectsAnEmptyListOfClasses(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A response schema must name at least one class');

        new ResponseSchema([]);
    }

    /**
     * Test that a list holding anything other than a class name is rejected.
     *
     * @return void
     */
    public function testRejectsAListHoldingANonStringElement(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A response schema must name each class as a string');

        new ResponseSchema([SignedInShape::class, 42]);
    }

    /**
     * Test that the directive is read back off a method declaration.
     *
     * @return void
     */
    public function testIsReadBackFromAMethodDeclaration(): void
    {
        $subject = new class {
            /**
             * Carry the directive under test on a method declaration.
             *
             * @return void
             */
            #[ResponseSchema([UserResource::class, PendingSignInShape::class], true)]
            public function index(): void {}
        };

        $directive = (new \ReflectionMethod($subject, 'index'))->getAttributes(ResponseSchema::class)[0]->newInstance();

        self::assertSame([UserResource::class, PendingSignInShape::class], $directive->schemas);
        self::assertTrue($directive->collection);
    }
}
