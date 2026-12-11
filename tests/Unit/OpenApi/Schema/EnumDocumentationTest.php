<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumDocumentation;
use Tests\Fixtures\Enums\Alternate\Tier as AlternateTier;
use Tests\Fixtures\Enums\Caseless;
use Tests\Fixtures\Enums\DeliveryChannel;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Enums\VerificationMethod;
use Tests\TestCase;

/**
 * Tests for the reader of an enum's declared documentation.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(EnumDocumentation::class)]
final class EnumDocumentationTest extends TestCase
{
    /**
     * Test that the title is the declared one, else the component name in
     * sentence case.
     *
     * @return void
     */
    public function testTitleIsDeclaredElseTheComponentNameInSentenceCase(): void
    {
        self::assertSame('Channel of delivery', EnumDocumentation::title(DeliveryChannel::class));
        self::assertSame('Verification method', EnumDocumentation::title(VerificationMethod::class));
        self::assertSame('Alternate tier', EnumDocumentation::title(AlternateTier::class));
    }

    /**
     * Test that the description is the declared one, or null.
     *
     * @return void
     */
    public function testDescriptionIsDeclaredOrNull(): void
    {
        self::assertSame('How a user proves they own an account.', EnumDocumentation::description(VerificationMethod::class));
        self::assertNull(EnumDocumentation::description(DeliveryChannel::class));
    }

    /**
     * Test that the type is integer for an int-backed enum, else string.
     *
     * @return void
     */
    public function testTypeIsIntegerForAnIntBackedEnumElseString(): void
    {
        self::assertSame('integer', EnumDocumentation::type(UserLevel::class));
        self::assertSame('string', EnumDocumentation::type(UserStatus::class));
        self::assertSame('string', EnumDocumentation::type(DeliveryChannel::class));
    }

    /**
     * Test that the cases are listed in declaration order with their backing
     * values and declared descriptions.
     *
     * @return void
     */
    public function testCasesCarryTheirBackingValuesAndDescriptions(): void
    {
        self::assertSame([
            ['name' => 'SMS', 'value' => 'sms', 'description' => 'A one-time code sent by **text message**.'],
            ['name' => 'EMAIL', 'value' => 'email', 'description' => null],
        ], EnumDocumentation::cases(VerificationMethod::class));

        self::assertSame([1, 2, 3], array_column(EnumDocumentation::cases(UserLevel::class), 'value'));
        self::assertSame(['ACTIVE', 'INACTIVE', 'BANNED'], array_column(EnumDocumentation::cases(UserStatus::class), 'name'));
    }

    /**
     * Test that a pure enum's cases carry their wire names.
     *
     * @return void
     */
    public function testPureEnumCasesCarryTheirWireNames(): void
    {
        self::assertSame([
            ['name' => 'PUSH_NOTIFICATION', 'value' => 'push_notification', 'description' => 'Pushed to the mobile app.'],
            ['name' => 'EMAIL', 'value' => 'email', 'description' => null],
        ], EnumDocumentation::cases(DeliveryChannel::class));
    }

    /**
     * Test that a pure enum's cases carry their wire names in upper case when
     * pure enum values are configured in upper case.
     *
     * @return void
     */
    public function testPureEnumCasesCarryUpperCaseWireNamesUnderUpper(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        self::assertSame(['PUSH_NOTIFICATION', 'EMAIL'], array_column(EnumDocumentation::cases(DeliveryChannel::class), 'value'));
    }

    /**
     * Test that an enum declaring no cases lists none.
     *
     * @return void
     */
    public function testCaselessEnumListsNoCases(): void
    {
        self::assertSame([], EnumDocumentation::cases(Caseless::class));
    }
}
