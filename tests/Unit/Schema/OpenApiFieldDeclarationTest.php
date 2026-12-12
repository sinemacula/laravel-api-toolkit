<?php

declare(strict_types = 1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        self::assertSame($declaration, $declaration->uniqueItems());
        self::assertSame($declaration, $declaration->minimum(0));
        self::assertSame($declaration, $declaration->maximum(1));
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
     * Test that an enum type references the enum's component, carrying the
     * field's nullability and annotations, and no type of its own.
     *
     * @return void
     */
    public function testEnumTypeReferencesTheEnum(): void
    {
        $schema = (new OpenApiFieldDeclaration(Field::scalar('status')))
            ->type(UserStatus::class)
            ->nullable()
            ->example('active')
            ->description('The status.')
            ->toSchema();

        self::assertEquals(new OpenApiFieldSchema(nullable: true, examples: ['active'], description: 'The status.', enumClass: UserStatus::class), $schema);
    }

    /**
     * Provide each JSON Schema type a field may declare.
     *
     * @return iterable<string, array{string}>
     */
    public static function jsonSchemaTypeProvider(): iterable
    {
        foreach (['string', 'integer', 'number', 'boolean', 'array', 'object'] as $type) {
            yield $type => [$type];
        }
    }

    /**
     * Test that each JSON Schema type is declared as given.
     *
     * @param  string  $type
     * @return void
     */
    #[DataProvider('jsonSchemaTypeProvider')]
    public function testJsonSchemaTypeIsDeclaredAsGiven(string $type): void
    {
        self::assertEquals(new OpenApiFieldSchema(type: $type), (new OpenApiFieldDeclaration(Field::scalar('value')))->type($type)->toSchema());
    }

    /**
     * Test that a type naming neither a JSON Schema type nor an enum is
     * refused.
     *
     * @param  string  $type
     * @return void
     */
    #[TestWith(['App\Missing'])]
    #[TestWith([\stdClass::class])]
    #[TestWith(['null'])]
    public function testRefusesATypeThatCannotBeExported(string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A type must be a JSON Schema type or an enum, "%s" given', $type));

        (new OpenApiFieldDeclaration(Field::scalar('status')))->type($type);
    }

    /**
     * Provide declarations an enum type refuses, declared before or after the
     * type, with the reason given.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration, bool, string}>
     */
    public static function refusedBesideAnEnumTypeProvider(): iterable
    {
        $format = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->format('uuid');
        $enum   = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->enum(['active']);
        $items  = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->items('string');

        yield 'a format after' => [$format, false, 'An enum type takes no format'];
        yield 'a format before' => [$format, true, 'An enum type takes no format'];
        yield 'enum values after' => [$enum, false, 'An enum type takes no enum() values, its component lists them'];
        yield 'enum values before' => [$enum, true, 'An enum type takes no enum() values, its component lists them'];
        yield 'items after' => [$items, false, 'A field declaring items must be an array'];
        yield 'items before' => [$items, true, 'A field declaring items must be an array'];
    }

    /**
     * Test that a format, enum values or items beside an enum type are refused,
     * whichever comes first.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $declare
     * @param  bool  $declaredFirst
     * @param  string  $message
     * @return void
     */
    #[DataProvider('refusedBesideAnEnumTypeProvider')]
    public function testRefusesWhatAnEnumTypeCannotCarry(\Closure $declare, bool $declaredFirst, string $message): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('status'));
        $declaration = $declaredFirst
            ? $declare($declaration)->type(UserStatus::class)
            : $declare($declaration->type(UserStatus::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $declaration->toSchema();
    }

    /**
     * Provide list declarations, with enum items among them.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration}>
     */
    public static function uniqueListProvider(): iterable
    {
        yield from self::listProvider();
        yield 'enum items' => [static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->items(UserStatus::class)];
    }

    /**
     * Test that a list may declare its items distinct.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $list
     * @return void
     */
    #[DataProvider('uniqueListProvider')]
    public function testAListDeclaresItsItemsUnique(\Closure $list): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('tags'));

        self::assertFalse($list($declaration)->toSchema()->uniqueItems);
        self::assertTrue($declaration->uniqueItems()->toSchema()->uniqueItems);
    }

    /**
     * Provide numeric types with bounds, each declared before or after the
     * type.
     *
     * @return iterable<string, array{string, float|int, float|int, bool}>
     */
    public static function boundsProvider(): iterable
    {
        yield 'integer, bounds after' => ['integer', 0, 10, false];
        yield 'integer, bounds before' => ['integer', 0, 10, true];
        yield 'number, bounds after' => ['number', 0.5, 2.5, false];
        yield 'number, bounds before' => ['number', 0.5, 2.5, true];
        yield 'equal bounds' => ['integer', 3, 3, false];
    }

    /**
     * Test that a number keeps its declared bounds as given, whichever comes
     * first.
     *
     * @param  string  $type
     * @param  float|int  $minimum
     * @param  float|int  $maximum
     * @param  bool  $boundsFirst
     * @return void
     */
    #[DataProvider('boundsProvider')]
    public function testANumberDeclaresItsBounds(string $type, float|int $minimum, float|int $maximum, bool $boundsFirst): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('duration'));
        $declaration = $boundsFirst
            ? $declaration->minimum($minimum)->maximum($maximum)->type($type)
            : $declaration->type($type)->minimum($minimum)->maximum($maximum);

        $schema = $declaration->toSchema();

        self::assertEquals(new OpenApiFieldSchema(type: $type, minimum: $minimum, maximum: $maximum), $schema);
        self::assertSame([$minimum, $maximum], [$schema->minimum, $schema->maximum]);
    }

    /**
     * Test that a single bound leaves the other unset.
     *
     * @return void
     */
    public function testASingleBoundLeavesTheOtherUnset(): void
    {
        $declaration = static fn (): OpenApiFieldDeclaration => (new OpenApiFieldDeclaration(Field::scalar('count')))->type('integer');

        self::assertEquals(new OpenApiFieldSchema(type: 'integer', minimum: 5), $declaration()->minimum(5)->toSchema());
        self::assertEquals(new OpenApiFieldSchema(type: 'integer', maximum: -5), $declaration()->maximum(-5)->toSchema());
    }

    /**
     * Provide each constraint on a type it does not apply to, declared before
     * or after the type, with the reason given.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration, string, bool, string}>
     */
    public static function inapplicableConstraintProvider(): iterable
    {
        foreach (self::constraintProvider() as $constraint => [$declare, $message]) {

            $types = $constraint === 'uniqueItems()' ? ['string', UserStatus::class] : ['string', 'array', UserStatus::class];

            foreach ($types as $type) {
                yield "{$constraint} before {$type}" => [$declare, $type, true, $message];
                yield "{$constraint} after {$type}" => [$declare, $type, false, $message];
            }
        }
    }

    /**
     * Test that unique items are refused unless the field is a list, and bounds
     * unless it is a number, whichever comes first.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $declare
     * @param  string  $type
     * @param  bool  $declaredFirst
     * @param  string  $message
     * @return void
     */
    #[DataProvider('inapplicableConstraintProvider')]
    public function testRefusesAConstraintItsTypeCannotCarry(\Closure $declare, string $type, bool $declaredFirst, string $message): void
    {
        $declaration = new OpenApiFieldDeclaration(Field::scalar('value'));
        $declaration = $declaredFirst ? $declare($declaration)->type($type) : $declare($declaration->type($type));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $declaration->toSchema();
    }

    /**
     * Provide each constraint with the reason it is refused on a type it does
     * not apply to.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration, string}>
     */
    public static function constraintProvider(): iterable
    {
        $unique     = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->uniqueItems();
        $minimum    = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->minimum(0);
        $maximum    = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->maximum(10);
        $notANumber = 'A field declaring minimum() or maximum() must be an integer or a number';

        yield 'uniqueItems()' => [$unique, 'A field declaring uniqueItems() must be an array'];
        yield 'minimum()' => [$minimum, $notANumber];
        yield 'maximum()' => [$maximum, $notANumber];
    }

    /**
     * Test that a constraint is refused on a field declaring no type.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $declare
     * @param  string  $message
     * @return void
     */
    #[DataProvider('constraintProvider')]
    public function testRefusesAConstraintWithoutAType(\Closure $declare, string $message): void
    {
        $declaration = $declare(new OpenApiFieldDeclaration(Field::scalar('value')));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $declaration->toSchema();
    }

    /**
     * Test that a minimum above the maximum is refused, whichever comes first.
     *
     * @param  bool  $minimumFirst
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRefusesAMinimumAboveTheMaximum(bool $minimumFirst): void
    {
        $declaration = (new OpenApiFieldDeclaration(Field::scalar('ratio')))->type('number');
        $declaration = $minimumFirst ? $declaration->minimum(1.5)->maximum(1) : $declaration->maximum(1)->minimum(1.5);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A field\'s minimum (1.5) must not be above its maximum (1)');

        $declaration->toSchema();
    }

    /**
     * Provide each bound setter with a value JSON cannot write.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration, string}>
     */
    public static function nonFiniteBoundProvider(): iterable
    {
        foreach (['NAN' => NAN, 'INF' => INF, '-INF' => -INF] as $name => $value) {

            $minimum = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->minimum($value);
            $maximum = static fn (OpenApiFieldDeclaration $declaration): OpenApiFieldDeclaration => $declaration->maximum($value);

            yield "minimum {$name}" => [$minimum, 'A minimum must be a finite number'];
            yield "maximum {$name}" => [$maximum, 'A maximum must be a finite number'];
        }
    }

    /**
     * Test that a bound JSON cannot write is refused.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration): \SineMacula\ApiToolkit\Schema\OpenApiFieldDeclaration  $declare
     * @param  string  $message
     * @return void
     */
    #[DataProvider('nonFiniteBoundProvider')]
    public function testRefusesANonFiniteBound(\Closure $declare, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $declare(new OpenApiFieldDeclaration(Field::scalar('ratio')));
    }

    /**
     * Test that a later type replaces an earlier one, enum or not.
     *
     * @return void
     */
    public function testLaterTypeReplacesAnEarlierOne(): void
    {
        $declaration = static fn (): OpenApiFieldDeclaration => new OpenApiFieldDeclaration(Field::scalar('status'));

        self::assertEquals(new OpenApiFieldSchema(type: 'string'), $declaration()->type(UserStatus::class)->type('string')->toSchema());
        self::assertEquals(new OpenApiFieldSchema(enumClass: UserStatus::class), $declaration()->type('string')->type(UserStatus::class)->toSchema());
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
