<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldDescriptions;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldDescriptions;
use Tests\Fixtures\OpenApi\ParityInput;

/**
 * Tests for the writer of a rules source's field descriptions.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(FieldDescriptions::class)]
final class FieldDescriptionsTest extends TestCase
{
    /** The schema translated from the source's rules */
    private const array SCHEMA = [
        'type'       => 'object',
        'properties' => [
            'address' => ['type' => ['object', 'null'], 'properties' => ['city' => ['type' => 'string']]],
            'items'   => ['type' => 'array', 'items' => ['allOf' => [['enum' => ['a']], ['type' => 'object', 'properties' => ['sku' => ['type' => 'string']]]]]],
            'slots'   => ['type' => ['object', 'array'], 'properties' => ['0' => ['type' => 'integer']]],
            'retired' => false,
        ],
    ];

    /**
     * Test that a source without the contract leaves the schema as it is.
     *
     * @return void
     */
    public function testSourceWithoutDescriptionsLeavesTheSchema(): void
    {
        self::assertSame(self::SCHEMA, (new FieldDescriptions)->apply(self::SCHEMA, ParityInput::class));
    }

    /**
     * Test that each description lands on the node its rules key names, nested,
     * beneath a wildcard, at a list index or at a container.
     *
     * @return void
     */
    public function testDescriptionsLandOnTheNodesTheirKeysName(): void
    {
        $source = new class implements DefinesFieldDescriptions {
            /**
             * Return the field descriptions keyed by rules key.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public static function fieldDescriptions(): array
            {
                return ['address.city' => 'The city.', 'items.*.sku' => 'The stock code.', 'slots.0' => 'The first slot.', 'items' => 'The lines ordered.'];
            }
        };

        $expected = self::SCHEMA;

        $expected['properties']['address']['properties']['city']['description']                   = 'The city.';
        $expected['properties']['items']['items']['allOf'][1]['properties']['sku']['description'] = 'The stock code.';
        $expected['properties']['slots']['properties']['0']['description']                        = 'The first slot.';
        $expected['properties']['items']['description']                                           = 'The lines ordered.';

        self::assertSame($expected, (new FieldDescriptions)->apply(self::SCHEMA, $source::class));
    }

    /**
     * Provide descriptions naming no declared field or not describing one, and
     * the message each fails with.
     *
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'unknown field' => ['nickname', 'A name.', 'The field description [%s] on %s names no field its rules declare.'];
        yield 'wildcard on an object' => ['address.*', 'A part.', 'The field description [%s] on %s names no field its rules declare.'];
        yield 'beneath a prohibition' => ['retired.reason', 'A reason.', 'The field description [%s] on %s names no field its rules declare.'];
        yield 'prohibited field' => ['retired', 'Retired.', 'The field description [%s] on %s names a field its rules prohibit.'];
        yield 'empty' => ['address.city', '', 'The field description [%s] on %s must be a non-blank string.'];
        yield 'whitespace' => ['address.city', " \n", 'The field description [%s] on %s must be a non-blank string.'];
        yield 'not a string' => ['address.city', 3, 'The field description [%s] on %s must be a non-blank string.'];
    }

    /**
     * Test that a description naming no field or a prohibited one, or not a
     * non-blank string, fails.
     *
     * @param  string  $key
     * @param  mixed  $description
     * @param  string  $message
     * @return void
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidDescriptionFails(string $key, mixed $description, string $message): void
    {
        $source = new class implements DefinesFieldDescriptions {
            /** @var array<string, mixed> The descriptions the source gives. */
            public static array $descriptions = [];

            /**
             * Return the field descriptions keyed by rules key.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public static function fieldDescriptions(): array
            {
                return self::$descriptions;
            }
        };

        $source::$descriptions = [$key => $description];

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf($message, $key, $source::class));

        (new FieldDescriptions)->apply(self::SCHEMA, $source::class);
    }
}
