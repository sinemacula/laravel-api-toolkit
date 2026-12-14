<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Schema\TypeRuleValues;
use Tests\TestCase;

/**
 * Tests for the type rule value reader.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TypeRuleValues::class)]
final class TypeRuleValuesTest extends TestCase
{
    /**
     * Provide the field's tokens, the values tested and the values its rules
     * accept.
     *
     * @return iterable<string, array{0: list<string>, 1: list<bool|int|string>, 2: list<bool|int|string>}>
     */
    public static function acceptedProvider(): iterable
    {
        yield from [
            'no type rule'        => [['required', 'max:3', 'enum-class:X', 'enum-values:[1]'], [1, 'a', true], [1, 'a', true]],
            'integer'             => [['integer'], [1, -3, '2', '-3', '02', ' 2', '2.0', 'a', true], [1, -3, '2', '-3']],
            'strict integer'      => [['integer:strict'], [1, '2', true], [1]],
            'quoted strict'       => [['integer:"strict"'], [1, '2'], [1]],
            'numeric'             => [['numeric'], [1, '0.5', '-2', '05', ' 1', '1e3', 'a', true], [1, '0.5', '-2']],
            'strict numeric'      => [['numeric:strict'], [1, '0.5'], [1]],
            'boolean'             => [['boolean'], [true, false, 0, 1, '0', '1', 2, 'true'], [true, false, 0, 1, '0', '1']],
            'strict boolean'      => [['boolean:strict'], [true, false, 0, '1'], [true, false]],
            'array'               => [['array'], [1, 'a'], []],
            'file'                => [['file'], [1, 'a'], []],
            'image'               => [['image'], [1, 'a'], []],
            'in'                  => [['in:1,"a,b"'], [1, '1', 2, 'a,b', true], [1, '1', 'a,b', true]],
            'in with a colon'     => [['in:a:b'], ['a:b', 'a'], ['a:b']],
            'in compares strings' => [['in:01'], [1, '1', '01'], ['01']],
            'every rule applies'  => [['string', 'boolean', 'in:1,2'], [1, '1', '2', true], ['1']],
        ];

        foreach (['string', 'date', 'date_format:Y', 'ip', 'email', 'uuid', 'ulid', 'url', 'ipv4', 'ipv6'] as $rule) {
            yield $rule . ' accepts only a string' => [[$rule], [1, 'a', true], ['a']];
        }
    }

    /**
     * Test that only the values every one of the field's rules accepts are
     * kept.
     *
     * @param  list<string>  $tokens
     * @param  list<bool|int|string>  $values
     * @param  list<bool|int|string>  $expected
     * @return void
     */
    #[DataProvider('acceptedProvider')]
    public function testKeepsTheValuesEveryRuleAccepts(array $tokens, array $values, array $expected): void
    {
        self::assertSame($expected, (new TypeRuleValues)->accepted($tokens, $values));
    }

    /**
     * Provide the field's tokens, the values, the type they are listed in and
     * the forms its rules accept.
     *
     * @return iterable<string, array{0: list<string>, 1: list<int|string>, 2: string|null, 3: list<bool|int|string>}>
     */
    public static function formsProvider(): iterable
    {
        yield from [
            'untyped'          => [[], [1, 'a'], null, [1, 'a']],
            'string'           => [['string'], [1, '-3', 'a'], 'string', ['1', '-3', 'a']],
            'integer'          => [['integer'], [1, '-3', '05', '0.5', 'a'], 'integer', [1, -3]],
            'number'           => [['numeric'], [1, '2', '0.5'], 'number', [1, 2]],
            'boolean'          => [['boolean:strict'], [0, 1, '0', '1', 2, 'a'], 'boolean', [false, true, false, true]],
            'array'            => [['array'], [1, 'a'], 'array', []],
            'refused form'     => [['string', 'in:1'], [1, 2], 'string', ['1']],
            'no accepted form' => [['integer:strict'], ['a'], 'integer', []],
        ];
    }

    /**
     * Test that each value is listed in the form the type carries it, where the
     * field's rules accept that form.
     *
     * @param  list<string>  $tokens
     * @param  list<int|string>  $values
     * @param  string|null  $type
     * @param  list<bool|int|string>  $expected
     * @return void
     */
    #[DataProvider('formsProvider')]
    public function testListsTheFormsTheRulesAcceptInTheType(array $tokens, array $values, ?string $type, array $expected): void
    {
        self::assertSame($expected, (new TypeRuleValues)->forms($tokens, $values, $type));
    }
}
