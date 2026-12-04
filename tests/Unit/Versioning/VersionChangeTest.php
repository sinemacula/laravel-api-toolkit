<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Versioning\RenameUserName;

/**
 * Tests for the base of a version change.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionChange::class)]
final class VersionChangeTest extends TestCase
{
    /**
     * Test that a change removes no operation unless it lists one.
     *
     * @return void
     */
    public function testChangeRemovesNoOperationByDefault(): void
    {
        self::assertSame([], (new RenameUserName)->removesOperations());
    }
}
