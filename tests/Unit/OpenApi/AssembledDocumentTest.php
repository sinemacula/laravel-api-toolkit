<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\AssembledDocument;

/**
 * Tests for the assembled document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(AssembledDocument::class)]
final class AssembledDocumentTest extends TestCase
{
    /**
     * Test that the assembled document exposes its document and the key column
     * of each operation.
     *
     * @return void
     */
    public function testExposesTheDocumentAndEachOperationsKeyColumn(): void
    {
        $assembled = new AssembledDocument(['openapi' => '3.1.0'], ['/users' => ['get' => 'users.id']]);

        self::assertSame(['openapi' => '3.1.0'], $assembled->document);
        self::assertSame(['/users' => ['get' => 'users.id']], $assembled->cursorColumns);
    }
}
