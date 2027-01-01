<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Schema\RequiredArrayKeys;

/**
 * Tests for the required array key reader.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequiredArrayKeys::class)]
final class RequiredArrayKeysTest extends TestCase
{
    /**
     * Provide rule tokens with whether they rule a list out.
     *
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function listProvider(): iterable
    {
        yield 'no rule' => [['array'], false];
        yield 'indices' => [['required_array_keys:0,12'], false];
        yield 'a name' => [['required_array_keys:0,a'], true];
        yield 'a name in a later rule' => [['required_array_keys:0', 'required_array_keys:a'], true];
        yield 'a padded index' => [['required_array_keys:00'], true];
        yield 'a negative index' => [['required_array_keys:-1'], true];
        yield 'a name ending in an index' => [['required_array_keys:a1'], true];
        yield 'a name starting with an index' => [['required_array_keys:1a'], true];
        yield 'an index before a newline' => [["required_array_keys:\"1\n\""], true];
    }

    /**
     * Test that only a key that is not a list index rules a list out.
     *
     * @param  list<string>  $tokens
     * @param  bool  $expected
     * @return void
     */
    #[DataProvider('listProvider')]
    public function testOnlyANamedKeyExcludesAList(array $tokens, bool $expected): void
    {
        self::assertSame($expected, (new RequiredArrayKeys)->hasNamedKey($tokens));
    }

    /**
     * Provide schemas and rule tokens with the schema they make.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, array<string, mixed>}>
     */
    public static function schemaProvider(): iterable
    {
        $either = ['type' => ['object', 'array', 'null']];
        $sized  = [...$either, 'maxItems' => 3];

        yield 'no rule' => [$sized, ['array'], $sized];
        yield 'an untyped field' => [['description' => 'Any'], ['required_array_keys:a'], ['description' => 'Any']];
        yield 'indices in any order' => [$either, ['required_array_keys:2,0'], [...$either, 'required' => ['2', '0'], 'properties' => [2 => [], 0 => []], 'minItems' => 3]];
        yield 'an index under a higher bound' => [['type' => 'array', 'minItems' => 4], ['required_array_keys:0'], ['type' => 'array', 'minItems' => 4]];
        yield 'a name' => [$either, ['required_array_keys:a'], ['type' => ['object', 'null'], 'required' => ['a'], 'properties' => ['a' => []]]];
        yield 'keys already required' => [
            ['type' => 'object', 'required' => ['b', 'a'], 'properties' => ['a' => ['type' => 'string']]],
            ['required_array_keys:a,c'],
            ['type' => 'object', 'required' => ['b', 'a', 'c'], 'properties' => ['a' => ['type' => 'string'], 'c' => []]],
        ];
        yield 'several rules' => [
            ['type' => 'object'],
            ['required_array_keys:a', 'required_array_keys:b'],
            ['type' => 'object', 'required' => ['a', 'b'], 'properties' => ['a' => [], 'b' => []]],
        ];
        yield 'a quoted name' => [['type' => 'object'], ['required_array_keys:"a,b"'], ['type' => 'object', 'required' => ['a,b'], 'properties' => ['a,b' => []]]];

        yield 'a name on a list' => [
            ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 2, 'uniqueItems' => true],
            ['required_array_keys:a'],
            ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'required' => ['a']],
        ];

        yield 'a name on an object closed to other keys' => [
            ['type' => ['object', 'array'], 'items' => ['type' => 'string'], 'additionalProperties' => false],
            ['required_array_keys:a'],
            ['type' => 'object', 'additionalProperties' => false, 'required' => ['a']],
        ];
    }

    /**
     * Test that the keys are required in each form the schema documents.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('schemaProvider')]
    public function testKeysAreRequiredInEachForm(array $schema, array $tokens, array $expected): void
    {
        self::assertSame($expected, (new RequiredArrayKeys)->apply($schema, $tokens));
    }
}
