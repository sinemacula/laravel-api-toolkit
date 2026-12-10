<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\GeneratedGuide;

/**
 * Tests for the generated reference guides.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(GeneratedGuide::class)]
final class GeneratedGuideTest extends TestCase
{
    /**
     * Test that each guide names its setting value and its file.
     *
     * @return void
     */
    public function testEachGuideNamesItsValueAndFile(): void
    {
        self::assertSame('error_catalogue', GeneratedGuide::ERROR_CATALOGUE->value);
        self::assertSame('40-error-catalogue.md', GeneratedGuide::ERROR_CATALOGUE->file());
        self::assertSame('enum_reference', GeneratedGuide::ENUM_REFERENCE->value);
        self::assertSame('50-enum-reference.md', GeneratedGuide::ENUM_REFERENCE->file());
        self::assertSame('query_surface', GeneratedGuide::QUERY_SURFACE->value);
        self::assertSame('60-query-surface-reference.md', GeneratedGuide::QUERY_SURFACE->file());
    }
}
