<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\ConditionalBranches;
use SineMacula\ApiToolkit\OpenApi\Examples\MissingValue;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;

/**
 * Tests for the conditional branch settler.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ConditionalBranches::class)]
final class ConditionalBranchesTest extends TestCase
{
    /** The pointer of the object schema every case settles */
    private const string BODY = '/components/schemas/Body';

    /** The properties of the object, in declared order */
    private const array NAMES = ['email', 'method', '2', 'challenge'];

    /** @var list<array{array<array-key, mixed>, array<array-key, mixed>}> The sets and required names each build was given. */
    private array $builds = [];

    /**
     * Test that the then branch a value meets adds the fields it requires in
     * declared order and drops those it forbids.
     *
     * @return void
     */
    public function testThenBranchAddsItsRequiredFieldsAndDropsItsForbiddenOnes(): void
    {
        $object = $this->settle(['method', '2'], ['method' => 'password']);

        self::assertEquals((object) ['email' => 'email', 'method' => 'password'], $object);
        self::assertSame([[['method', '2'], []], [['email', 'method'], ['email']]], $this->builds);
    }

    /**
     * Test that the else branch a value takes drops the fields it forbids, as
     * every other condition's branch applies too.
     *
     * @return void
     */
    public function testElseBranchDropsItsForbiddenFields(): void
    {
        $object = $this->settle(['email', 'method'], ['method' => 'passkey']);

        self::assertEquals((object) ['method' => 'passkey', 'challenge' => 'challenge'], $object);
    }

    /**
     * Test that a condition its own branch undoes settles on the last set it
     * built.
     *
     * @return void
     */
    public function testConditionItsBranchUndoesSettlesOnTheLastSetBuilt(): void
    {
        $schemas = SchemaDocument::of(['components' => ['schemas' => ['Body' => ['if' => ['required' => ['a']], 'then' => ['properties' => ['a' => false]]]]]]);
        $object  = (new ConditionalBranches($schemas))->settle(['a', 'b'], ['a', 'b'], $this->parts($schemas), $this->builder([]));

        self::assertEquals((object) ['b' => 'b'], $object);
        self::assertSame([[['a', 'b'], []], [['b'], []]], $this->builds);
    }

    /**
     * Test that a build without a value ends the settling with it.
     *
     * @return void
     */
    public function testBuildWithoutAValueIsReturned(): void
    {
        $missing = new MissingValue(self::BODY . '/properties/email');
        $schemas = $this->document();
        $build   = static fn (array $set): MissingValue|\stdClass => $set === ['method'] ? (object) ['method' => 'password'] : $missing;

        $object = (new ConditionalBranches($schemas))->settle(['method'], self::NAMES, $this->parts($schemas), $build);

        self::assertSame($missing, $object);
    }

    /**
     * Settle a set of the sign-in object's properties.
     *
     * @param  list<string>  $set
     * @param  array<string, string>  $values
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\MissingValue|\stdClass
     */
    private function settle(array $set, array $values): MissingValue|\stdClass
    {
        $schemas = $this->document();

        return (new ConditionalBranches($schemas))->settle($set, self::NAMES, $this->parts($schemas), $this->builder($values));
    }

    /**
     * Build a recording builder giving each field its own name as its value
     * unless the given values name one.
     *
     * @param  array<string, string>  $values
     * @return \Closure(list<string>, list<string>): \stdClass
     */
    private function builder(array $values): \Closure
    {
        return function (array $set, array $demanded) use ($values): \stdClass {
            $this->builds[] = [$set, $demanded];

            return (object) array_combine($set, array_map(static fn (string $name): string => $values[$name] ?? $name, $set));
        };
    }

    /**
     * Read the parts of the object schema.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @return array<string, array<array-key, mixed>>
     */
    private function parts(SchemaDocument $schemas): array
    {
        return $schemas->conjuncts(self::BODY, (array) $schemas->node(self::BODY));
    }

    /**
     * Register the sign-in object, whose method decides which fields it sends.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument
     */
    private function document(): SchemaDocument
    {
        return SchemaDocument::of(['components' => ['schemas' => ['Body' => [
            'type'       => 'object',
            'properties' => array_fill_keys(self::NAMES, ['type' => 'string']),
            'allOf'      => [
                [
                    'if'   => ['properties' => ['method' => ['const' => 'password']], 'required' => ['method']],
                    'then' => ['properties' => ['email' => ['type' => 'string'], '2' => false], 'required' => ['email']],
                    'else' => ['properties' => ['email' => false]],
                ],
                [
                    'if'   => ['properties' => ['method' => ['const' => 'passkey']], 'required' => ['method']],
                    'then' => ['required' => ['challenge']],
                ],
            ],
        ]]]]);
    }
}
