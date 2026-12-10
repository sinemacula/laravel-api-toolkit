<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\PathParameterExample;
use Tests\Fixtures\OpenApi\PathParameterExampleController;

/**
 * Tests for the PathParameterExample attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PathParameterExample::class)]
final class PathParameterExampleTest extends TestCase
{
    /**
     * Test that the name and value are carried, whatever the value's type.
     *
     * @param  float|int|string  $value
     * @return void
     */
    #[TestWith(['annual-report'])]
    #[TestWith([2])]
    #[TestWith([1.5])]
    public function testCarriesItsNameAndValue(float|int|string $value): void
    {
        $example = new PathParameterExample('document', $value);

        self::assertSame('document', $example->name);
        self::assertSame($value, $example->value);
    }

    /**
     * Test that an empty name is refused.
     *
     * @return void
     */
    public function testRefusesAnEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A path parameter example must name its parameter');

        new PathParameterExample('', 'annual-report');
    }

    /**
     * Test that the directive repeats on a method, read back in declaration
     * order.
     *
     * @return void
     */
    public function testRepeatsOnAMethodInDeclarationOrder(): void
    {
        $attributes = (new \ReflectionMethod(PathParameterExampleController::class, 'page'))->getAttributes(PathParameterExample::class);
        $target     = (new \ReflectionClass(PathParameterExample::class))->getAttributes(\Attribute::class)[0]->newInstance();

        self::assertSame(['document', 'page'], array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->name, $attributes));
        self::assertSame(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE, $target->flags);
    }
}
