<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\ChangeMigration;

/**
 * Tests for a change's migration.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ChangeMigration::class)]
final class ChangeMigrationTest extends TestCase
{
    /**
     * Test that the migration exposes the call before and after the change.
     *
     * @return void
     */
    public function testExposesTheCallBeforeAndAfterTheChange(): void
    {
        $migration = new ChangeMigration('`GET /reports/legacy`', '`GET /reports`');

        self::assertSame('`GET /reports/legacy`', $migration->before);
        self::assertSame('`GET /reports`', $migration->after);
    }
}
