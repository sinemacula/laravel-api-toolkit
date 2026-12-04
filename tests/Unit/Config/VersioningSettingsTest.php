<?php

declare(strict_types = 1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use Tests\Concerns\ReadsSettings;
use Tests\TestCase;

/**
 * Tests for the typed API versioning settings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersioningSettings::class)]
final class VersioningSettingsTest extends TestCase
{
    use ReadsSettings;

    /**
     * Test that versioning ships disabled, negotiating the api group through
     * the Api-Version header without a fallback or any version.
     *
     * @return void
     */
    public function testShippedSettingsNegotiateNothing(): void
    {
        self::assertFalse(VersioningSettings::isEnabled());
        self::assertSame('Api-Version', VersioningSettings::header());
        self::assertSame('api', VersioningSettings::group());
        self::assertNull(VersioningSettings::fallback());
        self::assertNull(VersioningSettings::registry()->find('2026-01-01'));
    }

    /**
     * Return the settings class under test.
     *
     * @return class-string
     */
    #[\Override]
    protected static function settings(): string
    {
        return VersioningSettings::class;
    }
}
