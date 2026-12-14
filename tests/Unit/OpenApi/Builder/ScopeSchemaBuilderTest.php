<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\ScopeSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use SineMacula\ApiToolkit\Schema\CompiledSchema;
use SineMacula\ApiToolkit\Schema\CompiledScopeDefinition;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\OpenApi\HttpsUrl;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the named scope schema builder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ScopeSchemaBuilder::class)]
final class ScopeSchemaBuilderTest extends TestCase
{
    /**
     * Test that each scope is keyed by its client name with its translated
     * arguments closed to others, described and marked conditional only where
     * declared so.
     *
     * @return void
     */
    public function testDescribesEachScopeByClientName(): void
    {
        $schema = new CompiledSchema([], scopes: [
            'upcoming' => new CompiledScopeDefinition('upcoming', 'upcoming'),
            'within'   => new CompiledScopeDefinition('within', 'near', ['km' => 'required|integer'], ['km'], 'Within km of the point.'),
            'mine'     => new CompiledScopeDefinition('mine', 'ownedByCaller', callerGuards: [static fn (): bool => true]),
        ]);

        self::assertSame([
            'upcoming' => ['parameters' => ['type' => 'object', 'additionalProperties' => false]],
            'within'   => [
                'description' => 'Within km of the point.',
                'parameters'  => ['type' => 'object', 'properties' => ['km' => ['type' => 'integer']], 'required' => ['km'], 'additionalProperties' => false],
            ],
            'mine' => ['parameters' => ['type' => 'object', 'additionalProperties' => false], 'conditional' => true],
        ], $this->builder()->build($schema, UserResource::class));
    }

    /**
     * Test that a string rule on a whole int-backed enum argument documents the
     * string forms the scope's validation accepts.
     *
     * @return void
     */
    public function testAStringRuledEnumArgumentListsTheStringsItsValidationAccepts(): void
    {
        $parameters = ['level' => ['required', 'string', Rule::enum(UserLevel::class)]];
        $schema     = new CompiledSchema([], scopes: ['ranked' => new CompiledScopeDefinition('ranked', 'ranked', $parameters, ['level'])]);

        self::assertSame(['type' => 'string', 'enum' => ['1', '2', '3']], $this->builder()->build($schema, UserResource::class)['ranked']['parameters']['properties']['level']);
        self::assertTrue(Validator::make(['level' => '2'], $parameters)->passes());
        self::assertFalse(Validator::make(['level' => 2], $parameters)->passes());
    }

    /**
     * Test that a schema declaring no scope describes none.
     *
     * @return void
     */
    public function testASchemaDeclaringNoScopeDescribesNone(): void
    {
        self::assertSame([], $this->builder()->build(new CompiledSchema([]), UserResource::class));
    }

    /**
     * Test that a scope argument validated by a rule object describing its
     * schema carries the keywords the rule describes.
     *
     * @return void
     */
    public function testArgumentCarriesTheSchemaItsRuleObjectDescribes(): void
    {
        $schema = new CompiledSchema([], scopes: [
            'linking' => new CompiledScopeDefinition('linking', 'linking', ['url' => ['required', 'string', new HttpsUrl]], ['url']),
        ]);

        self::assertSame(
            ['url' => ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://']],
            $this->builder()->build($schema, UserResource::class)['linking']['parameters']['properties'],
        );
    }

    /**
     * Test that a rule object contradicting an argument's rules fails, naming
     * the scope and its resource.
     *
     * @return void
     */
    public function testRuleObjectContradictingAnArgumentFailsNamingTheScope(): void
    {
        $schema = new CompiledSchema([], scopes: [
            'linking' => new CompiledScopeDefinition('linking', 'linking', ['url' => ['email', new HttpsUrl]], ['url']),
        ]);

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of the rule [%s] on the field [url] of the scope [linking] of %s sets [format] to a value its rules already set otherwise.',
            HttpsUrl::class,
            UserResource::class,
        ));

        $this->builder()->build($schema, UserResource::class);
    }

    /**
     * Build the builder under test.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\ScopeSchemaBuilder
     */
    private function builder(): ScopeSchemaBuilder
    {
        return new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder));
    }
}
