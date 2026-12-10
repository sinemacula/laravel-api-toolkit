<?php

declare(strict_types = 1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration;
use SineMacula\ApiToolkit\Schema\OpenApiFieldSchema;
use Tests\Fixtures\Enums\UserStatus;

/**
 * Tests for the OpenApiFieldDeclaration fluent carrier.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(OpenApiFieldDeclaration::class)]
final class OpenApiFieldDeclarationTest extends TestCase
{
    /**
     * Test that the fluent setters chain and freeze into a schema.
     *
     * @return void
     */
    public function testFluentSettersFreezeIntoSchema(): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('status'));

        $schema = $declaration
            ->type('string')
            ->format('email')
            ->nullable()
            ->enum(['a', 'b'])
            ->example('a')
            ->description('A status field')
            ->toSchema();

        self::assertInstanceOf(OpenApiFieldSchema::class, $schema);
        self::assertSame('string', $schema->type);
        self::assertSame('email', $schema->format);
        self::assertTrue($schema->nullable);
        self::assertSame(['a', 'b'], $schema->enum);
        self::assertSame(['a'], $schema->examples);
        self::assertSame('A status field', $schema->description);
        self::assertFalse($schema->undocumented);
    }

    /**
     * Test that an explicit null example is kept, apart from no example.
     *
     * @return void
     */
    public function testExplicitNullExampleIsKept(): void
    {
        self::assertSame([null], (new OpenApiFieldDeclaration(Field::scalar('name')))->example(null)->toSchema()->examples);
        self::assertNull((new OpenApiFieldDeclaration(Field::scalar('name')))->toSchema()->examples);
    }

    /**
     * Test that each setter returns the same carrier for chaining.
     *
     * @return void
     */
    public function testSettersReturnSelf(): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('name'));

        self::assertSame($declaration, $declaration->type('string'));
        self::assertSame($declaration, $declaration->format('uuid'));
        self::assertSame($declaration, $declaration->nullable());
        self::assertSame($declaration, $declaration->enum(['x']));
        self::assertSame($declaration, $declaration->example('x'));
        self::assertSame($declaration, $declaration->description('desc'));
        self::assertSame($declaration, $declaration->items('string'));
    }

    /**
     * Test that nullable defaults to true and accepts an explicit false.
     *
     * @return void
     */
    public function testNullableAcceptsExplicitFalse(): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('name'));

        $schema = $declaration->type('string')->nullable(false)->toSchema();

        self::assertFalse($schema->nullable);
    }

    /**
     * Test that end() returns the owning definition.
     *
     * @return void
     */
    public function testEndReturnsParentDefinition(): void
    {
        $field       = Field::scalar('email');
        $declaration = new OpenApiFieldDeclaration($field);

        self::assertSame($field, $declaration->end());
    }

    /**
     * Test that a freshly constructed declaration freezes to an empty schema.
     *
     * @return void
     */
    public function testEmptyDeclarationFreezesToEmptySchema(): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('name'));

        $schema = $declaration->toSchema();

        self::assertNull($schema->type);
        self::assertNull($schema->format);
        self::assertFalse($schema->nullable);
        self::assertNull($schema->enum);
        self::assertNull($schema->description);
        self::assertFalse($schema->undocumented);
    }

    /**
     * Test that enum items make the field a list of the enum's component.
     *
     * @return void
     */
    public function testEnumItemsMakeTheFieldAListOfTheEnum(): void
    {
        $schema = (new OpenApiFieldDeclaration(Field::scalar('statuses')))->items(UserStatus::class)->toSchema();

        self::assertSame('array', $schema->type);
        self::assertEquals(new OpenApiFieldSchema(enumClass: UserStatus::class), $schema->items);
    }

    /**
     * Test that items of a JSON Schema type carry their format, if any.
     *
     * @return void
     */
    public function testTypedItemsCarryTheirFormat(): void
    {
        $schema = (new OpenApiFieldDeclaration(Field::scalar('references')))->items('string', 'uuid')->toSchema();

        self::assertSame('array', $schema->type);
        self::assertEquals(new OpenApiFieldSchema(type: 'string', format: 'uuid'), $schema->items);
        self::assertEquals(new OpenApiFieldSchema(type: 'integer'), (new OpenApiFieldDeclaration(Field::scalar('counts')))->items('integer')->toSchema()->items);
    }

    /**
     * Test that the field's own nullability and annotations describe the list,
     * not its items.
     *
     * @return void
     */
    public function testNullabilityAndAnnotationsDescribeTheList(): void
    {
        $schema = (new OpenApiFieldDeclaration(Field::scalar('statuses')))
            ->items(UserStatus::class)
            ->nullable()
            ->example(['active'])
            ->description('The statuses.')
            ->toSchema();

        self::assertTrue($schema->nullable);
        self::assertSame([['active']], $schema->examples);
        self::assertSame('The statuses.', $schema->description);
        self::assertEquals(new OpenApiFieldSchema(enumClass: UserStatus::class), $schema->items);
    }

    /**
     * Provide a type and items declared in either order.
     *
     * @return iterable<string, array{bool}>
     */
    public static function declarationOrderProvider(): iterable
    {
        yield 'type first' => [true];
        yield 'items first' => [false];
    }

    /**
     * Test that items may restate the array type, whichever comes first.
     *
     * @param  bool  $typeFirst
     * @return void
     */
    #[DataProvider('declarationOrderProvider')]
    public function testItemsAcceptAnArrayTypeInEitherOrder(bool $typeFirst): void
    {
        self::assertSame('array', $this->declareItemsAndType('array', $typeFirst)->toSchema()->type);
    }

    /**
     * Test that items are refused on another type, whichever comes first.
     *
     * @param  bool  $typeFirst
     * @return void
     */
    #[DataProvider('declarationOrderProvider')]
    public function testItemsAreRefusedOnAnotherTypeInEitherOrder(bool $typeFirst): void
    {
        $declaration = $this->declareItemsAndType('string', $typeFirst);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A field declaring items must be an array');

        $declaration->toSchema();
    }

    /**
     * Provide item declarations that are refused, with the reason given.
     *
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function refusedItemsProvider(): iterable
    {
        yield 'a missing class' => ['App\Missing', null, 'An item type must be a JSON Schema type or an enum, "App\Missing" given'];
        yield 'the null type' => ['null', null, 'An item type must be a JSON Schema type or an enum, "null" given'];
        yield 'an enum with a format' => [UserStatus::class, 'uuid', 'An enum item takes no format'];
    }

    /**
     * Test that items naming neither a JSON Schema type nor an enum, or an enum
     * with a format, are refused.
     *
     * @param  string  $type
     * @param  string|null  $format
     * @param  string  $message
     * @return void
     */
    #[DataProvider('refusedItemsProvider')]
    public function testRefusesItemsThatCannotBeExported(string $type, ?string $format, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new OpenApiFieldDeclaration(Field::scalar('tags')))->items($type, $format);
    }

    /**
     * Provide declarations that make the field a list.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration}>
     */
    public static function listProvider(): iterable
    {
        yield 'an array type' => [static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->type('array')];
        yield 'items' => [static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->items('string')];
    }

    /**
     * Test that an enum, which describes a single value, is refused on a list.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $list
     * @return void
     */
    #[DataProvider('listProvider')]
    public function testEnumIsRefusedOnAList(\Closure $list): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('enum() describes a single value; declare an array field\'s items with items()');

        $list(new OpenApiFieldDeclaration(Field::scalar('tags')))->enum(['a'])->toSchema();
    }

    /**
     * Declare enum items and the given type in the given order.
     *
     * @param  string  $type
     * @param  bool  $typeFirst
     * @return \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration
     */
    private function declareItemsAndType(string $type, bool $typeFirst): OpenApiFieldDeclaration
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('statuses'));

        return $typeFirst
            ? $declaration->type($type)->items(UserStatus::class)
            : $declaration->items(UserStatus::class)->type($type);
    }
}
