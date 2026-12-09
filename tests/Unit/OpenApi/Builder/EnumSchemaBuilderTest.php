<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException;
use Tests\Fixtures\Enums\Alternate\Tier as AlternateTier;
use Tests\Fixtures\Enums\CollidingPlatform;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Enums\Naming\Tier;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\Ranking\Tier as RankingTier;
use Tests\Fixtures\Enums\UserLevel;
use Tests\Fixtures\Enums\UserStatus;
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

        self::assertSame(['UserStatus' => ['type' => 'string', 'enum' => ['active', 'inactive', 'banned']]], $schemas);
    }

    /**
     * Test that an int-backed enum emits an integer component of its values.
     *
     * @return void
     */
    public function testIntBackedEnumEmitsIntegerComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([UserLevel::class]);

        self::assertSame(['UserLevel' => ['type' => 'integer', 'enum' => [1, 2, 3]]], $schemas);
    }

    /**
     * Test that a non-backed enum emits its lowercased case names.
     *
     * @return void
     */
    public function testNonBackedEnumEmitsLowercaseNameComponent(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([DocumentFormat::class]);

        self::assertSame(['DocumentFormat' => ['type' => 'string', 'enum' => ['pdf', 'html']]], $schemas);
    }

    /**
     * Test that multi-word pure enum cases are lowercased in declaration order.
     *
     * @return void
     */
    public function testPureEnumComponentListsLowercaseNamesInDeclarationOrder(): void
    {
        $schemas = (new EnumSchemaBuilder)->build([Platform::class]);

        self::assertSame(['Platform' => ['type' => 'string', 'enum' => ['web', 'mobile_app', 'desktop']]], $schemas);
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

        self::assertSame(['Platform' => ['type' => 'string', 'enum' => ['WEB', 'MOBILE_APP', 'DESKTOP']]], $schemas);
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

        self::assertSame(['UserStatus' => ['type' => 'string', 'enum' => ['active', 'inactive', 'banned']]], $schemas);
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
