<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException;
use Tests\Fixtures\Enums\Alternate\Tier as AlternateTier;
use Tests\Fixtures\Enums\Caseless;
use Tests\Fixtures\Enums\CollidingPlatform;
use Tests\Fixtures\Enums\DeliveryChannel;
use Tests\Fixtures\Enums\DescribedCode;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Enums\Naming\Tier;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\Ranking\Tier as RankingTier;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Enums\VerificationMethod;
use Tests\TestCase;

/**
 * Tests for the EnumSchemaBuilder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(EnumSchemaBuilder::class)]
final class EnumSchemaBuilderTest extends TestCase
{
    /** @var string The message naming a component name and both its sources */
    private const string COLLISION_MESSAGE = 'The OpenAPI component schema name "%s" is derived by both [%s] and [%s]. Disambiguate one with the #[SchemaName] attribute.';

    /**
     * Test that a string-backed enum emits a string component of its values.
     *
     * @return void
     */
    public function testStringBackedEnumEmitsStringComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([UserStatus::class]);

        self::assertSame(['UserStatus' => ['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']]], $schemas);
    }

    /**
     * Test that an int-backed enum emits an integer component of its values.
     *
     * @return void
     */
    public function testIntBackedEnumEmitsIntegerComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([UserLevel::class]);

        self::assertSame(['UserLevel' => ['title' => 'User level', 'type' => 'integer', 'enum' => [1, 2, 3]]], $schemas);
    }

    /**
     * Test that a non-backed enum emits its lowercased case names.
     *
     * @return void
     */
    public function testNonBackedEnumEmitsLowercaseNameComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([DocumentFormat::class]);

        self::assertSame(['DocumentFormat' => ['title' => 'Document format', 'type' => 'string', 'enum' => ['pdf', 'html']]], $schemas);
    }

    /**
     * Test that multi-word pure enum cases are lowercased in declaration order.
     *
     * @return void
     */
    public function testPureEnumComponentListsLowercaseNamesInDeclarationOrder(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([Platform::class]);

        self::assertSame(['Platform' => ['title' => 'Platform', 'type' => 'string', 'enum' => ['web', 'mobile_app', 'desktop']]], $schemas);
    }

    /**
     * Test that a pure enum component lists its upper snake case names when
     * pure enum values are configured in upper case.
     *
     * @return void
     */
    public function testPureEnumComponentListsUpperCaseNamesUnderUpper(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        $schemas = (new EnumSchemaBuilder)->build([Platform::class]);

        self::assertSame(['Platform' => ['title' => 'Platform', 'type' => 'string', 'enum' => ['WEB', 'MOBILE_APP', 'DESKTOP']]], $schemas);
    }

    /**
     * Test that a backed enum component keeps its values whatever the letter
     * case of pure enum values.
     *
     * @return void
     */
    public function testBackedEnumIsUnaffectedByThePureEnumCase(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        $schemas = (new EnumSchemaBuilder)->build([UserStatus::class]);

        self::assertSame(['UserStatus' => ['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']]], $schemas);
    }

    /**
     * Test that a described enum carries its description and the descriptions
     * of the cases declaring one, keyed by value.
     *
     * @return void
     */
    public function testDescribedEnumCarriesItsDescriptionAndCaseDescriptions(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([VerificationMethod::class]);

        self::assertSame(['VerificationMethod' => [
            'title'              => 'Verification method',
            'description'        => 'How a user proves they own an account.',
            'type'               => 'string',
            'enum'               => ['sms', 'email'],
            'x-enumDescriptions' => ['sms' => 'A one-time code sent by **text message**.'],
        ]], $schemas);
    }

    /**
     * Test that numeric case values key the case descriptions in declaration
     * order.
     *
     * @return void
     */
    public function testNumericValuesKeyTheCaseDescriptions(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([DescribedCode::class]);

        self::assertSame(['DescribedCode' => [
            'title'              => 'Described code',
            'type'               => 'string',
            'enum'               => ['0', '1'],
            'x-enumDescriptions' => [0 => 'The request was refused.', 1 => 'The request was accepted.'],
        ]], $schemas);
    }

    /**
     * Test that a pure enum keys its case descriptions by wire name, in the
     * configured letter case, under its declared title.
     *
     * @return void
     */
    public function testPureEnumKeysCaseDescriptionsByWireNameUnderItsDeclaredTitle(): void
    {
        $expected = static fn (string $push, string $email): array => ['DeliveryChannel' => [
            'title'              => 'Channel of delivery',
            'type'               => 'string',
            'enum'               => [$push, $email],
            'x-enumDescriptions' => [$push => 'Pushed to the mobile app.'],
        ]];

        self::assertSame($expected('push_notification', 'email'), (new EnumSchemaBuilder)->build([DeliveryChannel::class]));

        Config::set('api-toolkit.enums.pure_case', 'upper');

        self::assertSame($expected('PUSH_NOTIFICATION', 'EMAIL'), (new EnumSchemaBuilder)->build([DeliveryChannel::class]));
    }

    /**
     * Test that an enum declaring no cases lists no values.
     *
     * @return void
     */
    public function testCaselessEnumListsNoValues(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([Caseless::class]);

        self::assertSame(['Caseless' => ['title' => 'Caseless', 'type' => 'string', 'enum' => []]], $schemas);
    }

    /**
     * Test that pure enum cases sharing a wire name fail loud.
     *
     * @return void
     */
    public function testPureEnumWithCollidingCaseNamesThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(CollidingPlatform::class);

        (new EnumSchemaBuilder)->build([CollidingPlatform::class]);
    }

    /**
     * Test that a #[SchemaName] override keys the component under that name.
     *
     * @return void
     */
    public function testSchemaNameOverrideKeysTheComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([AlternateTier::class]);

        self::assertArrayHasKey('AlternateTier', $schemas);
        self::assertArrayNotHasKey('Tier', $schemas);
    }

    /**
     * Test that two enums sharing a basename fail loud, naming both classes.
     *
     * @return void
     */
    public function testTwoEnumsSharingABasenameThrow(): void
    {
        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(self::COLLISION_MESSAGE, 'Tier', Tier::class, RankingTier::class));

        (new EnumSchemaBuilder)->build([Tier::class, RankingTier::class]);
    }

    /**
     * Test that a #[SchemaName] override disambiguates colliding enums.
     *
     * @return void
     */
    public function testSchemaNameOverrideResolvesTheEnumCollision(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([Tier::class, AlternateTier::class]);

        self::assertArrayHasKey('Tier', $schemas);
        self::assertArrayHasKey('AlternateTier', $schemas);
    }

    /**
     * Test that an enum colliding with a resource name fails loud, naming both.
     *
     * @return void
     */
    public function testEnumCollidingWithAReservedResourceNameThrows(): void
    {
        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(self::COLLISION_MESSAGE, 'UserStatus', 'App\UserStatusResource', UserStatus::class));

        (new EnumSchemaBuilder)->build([UserStatus::class], ['UserStatus' => 'App\UserStatusResource']);
    }
}
