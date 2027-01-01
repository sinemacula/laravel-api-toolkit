<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldLocator;

/**
 * Tests for the finder of the node a rules key names.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(FieldLocator::class)]
final class FieldLocatorTest extends TestCase
{
    /** The schema translated from a source's rules */
    private const array SCHEMA = [
        'type'       => 'object',
        'properties' => [
            'address' => ['type' => ['object', 'null'], 'properties' => ['city' => ['type' => 'string']]],
            'items'   => ['type' => 'array', 'items' => ['allOf' => [['enum' => ['a']], ['type' => 'object', 'properties' => ['sku' => ['type' => 'string']]]]]],
            'codes'   => ['allOf' => [['properties' => ['first' => ['type' => 'string']]], ['properties' => ['second' => ['type' => 'string']]]]],
            'slots'   => ['type' => ['object', 'array'], 'properties' => ['0' => ['type' => 'integer']]],
            'labels'  => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]],
            'flags'   => ['type' => ['object', 'array'], 'items' => ['enum' => ['a']], 'additionalProperties' => ['enum' => ['a']]],
            'closed'  => ['type' => 'object', 'additionalProperties' => false],
            'retired' => false,
        ],
    ];

    /**
     * Provide rules keys and the path to the node each names.
     *
     * @return iterable<string, array{string, list<int|string>}>
     */
    public static function locatedProvider(): iterable
    {
        yield 'nested property' => ['address.city', ['properties', 'address', 'properties', 'city']];
        yield 'container' => ['address', ['properties', 'address']];
        yield 'wildcard items' => ['items.*', ['properties', 'items', 'items']];
        yield 'wildcard values of an object' => ['labels.*', ['properties', 'labels', 'additionalProperties']];
        yield 'property of an object value' => ['labels.*.text', ['properties', 'labels', 'additionalProperties', 'properties', 'text']];
        yield 'wildcard items beside object values' => ['flags.*', ['properties', 'flags', 'items']];
        yield 'property of an item conjunct' => ['items.*.sku', ['properties', 'items', 'items', 'allOf', 1, 'properties', 'sku']];
        yield 'property of the first conjunct' => ['codes.first', ['properties', 'codes', 'allOf', 0, 'properties', 'first']];
        yield 'property of the second conjunct' => ['codes.second', ['properties', 'codes', 'allOf', 1, 'properties', 'second']];
        yield 'list index' => ['slots.0', ['properties', 'slots', 'properties', '0']];
        yield 'prohibited field' => ['retired', ['properties', 'retired']];
    }

    /**
     * Test that a rules key locates the node it names.
     *
     * @param  string  $key
     * @param  list<int|string>  $path
     * @return void
     */
    #[DataProvider('locatedProvider')]
    public function testKeyLocatesTheNodeItNames(string $key, array $path): void
    {
        self::assertSame($path, (new FieldLocator)->locate(self::SCHEMA, $key));
    }

    /**
     * Provide rules keys naming no node.
     *
     * @return iterable<string, array{string}>
     */
    public static function unlocatedProvider(): iterable
    {
        yield 'unknown field' => ['nickname'];
        yield 'unknown nested field' => ['address.zip'];
        yield 'wildcard on an object' => ['address.*'];
        yield 'wildcard on a closed object' => ['closed.*'];
        yield 'beneath a scalar' => ['slots.0.value'];
        yield 'beneath a prohibition' => ['retired.reason'];
    }

    /**
     * Test that a rules key naming no node locates nothing.
     *
     * @param  string  $key
     * @return void
     */
    #[DataProvider('unlocatedProvider')]
    public function testKeyNamingNoNodeLocatesNothing(string $key): void
    {
        self::assertNull((new FieldLocator)->locate(self::SCHEMA, $key));
    }

    /**
     * Test that a path reads the node it leads to, and null where it leads
     * nowhere.
     *
     * @return void
     */
    public function testPathReadsTheNodeItLeadsTo(): void
    {
        $locator = new FieldLocator;

        self::assertFalse($locator->read(self::SCHEMA, ['properties', 'retired']));
        self::assertSame(['type' => 'string'], $locator->read(self::SCHEMA, ['properties', 'address', 'properties', 'city']));
        self::assertSame(self::SCHEMA, $locator->read(self::SCHEMA, []));
        self::assertNull($locator->read(self::SCHEMA, ['properties', 'nickname']));
        self::assertNull($locator->read(self::SCHEMA, ['type', 'object']));
    }

    /**
     * Test that an update changes only the node its path leads to.
     *
     * @return void
     */
    public function testUpdateChangesOnlyTheLocatedNode(): void
    {
        $path     = ['properties', 'items', 'items', 'allOf', 1, 'properties', 'sku'];
        $expected = self::SCHEMA;

        $expected['properties']['items']['items']['allOf'][1]['properties']['sku']['description'] = 'The stock code.';

        self::assertSame($expected, (new FieldLocator)->update(self::SCHEMA, $path, static fn (array $node): array => [...$node, 'description' => 'The stock code.']));
    }
}
