<?php

declare(strict_types = 1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Schema\BatchField;
use SineMacula\ApiToolkit\Schema\BatchLoad;
use SineMacula\ApiToolkit\Schema\OpenApiFieldSchema;
use Tests\Fixtures\Resources\PresenceResource;

/**
 * Tests for the batched field definition.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(BatchField::class)]
#[CoversClass(BatchLoad::class)]
final class BatchFieldTest extends TestCase
{
    /**
     * Test that a bare field carries its loader alone.
     *
     * @return void
     */
    public function testABareFieldCarriesItsLoader(): void
    {
        $loader = static fn (): array => [];

        self::assertEquals(['score' => ['batch' => new BatchLoad($loader)]], BatchField::of('score', $loader)->toArray());
    }

    /**
     * Test that every modifier reaches the definition, under the alias.
     *
     * @return void
     */
    public function testEveryModifierReachesTheDefinition(): void
    {
        $loader = static fn (): array => [];
        $guard  = static fn (): bool => true;

        $field = BatchField::of('presence', $loader, 'status')
            ->resource(PresenceResource::class)
            ->batchSize(1)
            ->emptyAs('unknown')
            ->needs('id')
            ->extras('organization')
            ->guard($guard)
            ->visibleTo($guard)
            ->transform($guard);

        $field->openapi()->type('string');

        $definition = $field->toArray()['status'];

        self::assertEquals(new BatchLoad($loader, false, 1, 'unknown'), $definition['batch']);
        self::assertSame(PresenceResource::class, $definition['resource']);
        self::assertSame(['id'], $definition['needs']);
        self::assertSame(['organization'], $definition['extras']);
        self::assertSame([[$guard], [$guard], [$guard]], [$definition['guards'], $definition['caller_guards'], $definition['transformers']]);
        self::assertInstanceOf(OpenApiFieldSchema::class, $definition['openapi']);
    }

    /**
     * Test that a list is empty by default and may declare another empty value,
     * and that the last of the two renderings wins.
     *
     * @return void
     */
    public function testAListIsEmptyByDefault(): void
    {
        $loader = static fn (): array => [];
        $list   = BatchField::of('sessions', $loader)->listOf(PresenceResource::class);

        self::assertEquals(new BatchLoad($loader, true, null, []), $list->toArray()['sessions']['batch']);
        self::assertEquals(new BatchLoad($loader, true), $list->emptyAs(null)->toArray()['sessions']['batch']);
        self::assertEquals(new BatchLoad($loader), $list->resource(PresenceResource::class)->toArray()['sessions']['batch']);
    }

    /**
     * Test that a batch must hold a model.
     *
     * @return void
     */
    public function testRefusesAnEmptyBatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A batch size must be at least 1');

        BatchField::of('score', static fn (): array => [])->batchSize(0);
    }
}
