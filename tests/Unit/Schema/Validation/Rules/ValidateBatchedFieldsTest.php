<?php

declare(strict_types = 1);

namespace Tests\Unit\Schema\Validation\Rules;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Schema\BatchLoad;
use SineMacula\ApiToolkit\Schema\CompiledFieldDefinition;
use SineMacula\ApiToolkit\Schema\CompiledSchema;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateBatchedFields;
use Tests\Fixtures\Resources\BatchedUserResource;
use Tests\Fixtures\Resources\NestedBatchUserResource;
use Tests\TestCase;

/**
 * Tests for the ValidateBatchedFields validation rule.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ValidateBatchedFields::class)]
final class ValidateBatchedFieldsTest extends TestCase
{
    /**
     * Test that values rendering no batched field, and relations that do, are
     * accepted.
     *
     * @return void
     */
    public function testAcceptsValuesThatRenderNoBatchedField(): void
    {
        $rule = new ValidateBatchedFields;

        self::assertSame([], $rule->validate(BatchedUserResource::class, null, SchemaCompiler::compile(BatchedUserResource::class)));
        self::assertSame([], $rule->validate(NestedBatchUserResource::class, null, SchemaCompiler::compile(NestedBatchUserResource::class)));
    }

    /**
     * Test that a value rendering a batched field at any depth is refused.
     *
     * @return void
     */
    public function testRefusesAValueThatRendersABatchedField(): void
    {
        $schema = new CompiledSchema(fields: [
            'friend' => new CompiledFieldDefinition(
                accessor    : null,
                compute     : null,
                relation    : null,
                resource    : NestedBatchUserResource::class,
                fields      : null,
                constraint  : null,
                extras      : [],
                needs       : [],
                guards      : [],
                transformers: [],
                batch       : new BatchLoad(static fn (): array => []),
            ),
        ]);

        $errors = (new ValidateBatchedFields)->validate(BatchedUserResource::class, null, $schema);

        self::assertCount(1, $errors);
        self::assertSame('friend', $errors[0]->fieldKey);
        self::assertSame(sprintf('Batched field renders %s, which itself renders a batched field', NestedBatchUserResource::class), $errors[0]->defect);
    }
}
