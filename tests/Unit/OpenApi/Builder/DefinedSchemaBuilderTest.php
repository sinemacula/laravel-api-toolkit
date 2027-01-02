<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Builder\DefinedSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Fixtures\Enums\SelfDescribingPlan;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\Alternate\SignedInShape as AlternateSignedInShape;
use Tests\Fixtures\OpenApi\ConfigurableShape;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\OneTimeCodeShape;
use Tests\Fixtures\OpenApi\OtherConfigurableShape;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\OpenApi\TitledShape;
use Tests\Fixtures\OpenApi\UserNamedShape;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;

/**
 * Tests for the DefinedSchemaBuilder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DefinedSchemaBuilder::class)]
final class DefinedSchemaBuilderTest extends TestCase
{
    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry The registry of the enums the document references */
    private EnumSchemaRegistry $enums;

    /**
     * Start each test with no enum referenced.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->enums = new EnumSchemaRegistry;
    }

    /**
     * Clear the schemas a test gave the configurable shapes.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        ConfigurableShape::$schema      = [];
        OtherConfigurableShape::$schema = [];

        parent::tearDown();
    }

    /**
     * Test that each class is keyed and titled by its short name, title first.
     *
     * @return void
     */
    public function testComponentIsKeyedAndTitledByShortName(): void
    {
        $claimed = [];

        $schemas = $this->build([WidgetShape::class, SignedInShape::class], [], $claimed);

        self::assertSame([
            'WidgetShape'   => ['title' => 'Widget Shape', ...WidgetShape::schema()],
            'SignedInShape' => ['title' => 'Signed In Shape', ...SignedInShape::schema()],
        ], $schemas);
        self::assertSame('title', array_key_first($schemas['WidgetShape']));
    }

    /**
     * Test that a #[SchemaName] override names and titles the component.
     *
     * @return void
     */
    public function testSchemaNameOverrideNamesAndTitlesTheComponent(): void
    {
        $claimed = [];

        $schemas = $this->build([MfaChallengeShape::class], [], $claimed);

        self::assertSame(['MfaChallenge' => ['title' => 'Mfa Challenge', ...MfaChallengeShape::schema()]], $schemas);
    }

    /**
     * Test that a #[Title] titles the component and leaves its name.
     *
     * @return void
     */
    public function testTitleAttributeTitlesTheComponent(): void
    {
        $claimed = [];

        self::assertSame(
            ['OneTimeCodeShape' => ['title' => 'One-time passcode', 'type' => 'object']],
            $this->build([OneTimeCodeShape::class], [], $claimed),
        );
    }

    /**
     * Test that a title the fragment declares wins and stays the first key.
     *
     * @return void
     */
    public function testFragmentTitleWins(): void
    {
        $claimed = [];

        $schemas = $this->build([TitledShape::class], [], $claimed);

        self::assertSame(['TitledShape' => ['title' => 'Titled shape', 'type' => 'object']], $schemas);
    }

    /**
     * Test that every built name is written into the claimed map.
     *
     * @return void
     */
    public function testNamesAreClaimed(): void
    {
        $claimed = ['User' => UserResource::class];

        $this->build([WidgetShape::class, MfaChallengeShape::class], [], $claimed);

        self::assertSame([
            'User'         => UserResource::class,
            'WidgetShape'  => WidgetShape::class,
            'MfaChallenge' => MfaChallengeShape::class,
        ], $claimed);
    }

    /**
     * Test that a name already reserved by another source fails loud.
     *
     * @return void
     */
    public function testReservedNameFailsLoud(): void
    {
        $claimed = ['User' => UserResource::class];

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "User" is derived by both [%s] and [%s].'
                . ' Disambiguate one with the #[SchemaName] attribute.',
            UserResource::class,
            UserNamedShape::class,
        ));

        $this->build([UserNamedShape::class], [], $claimed);
    }

    /**
     * Test that two classes sharing a short name fail loud.
     *
     * @return void
     */
    public function testSharedShortNameFailsLoud(): void
    {
        $claimed = [];

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "SignedInShape" is derived by both [%s] and [%s].'
                . ' Disambiguate one with the #[SchemaName] attribute.',
            SignedInShape::class,
            AlternateSignedInShape::class,
        ));

        $this->build([SignedInShape::class, AlternateSignedInShape::class], [], $claimed);
    }

    /**
     * Test that an enum shape no enum reference claims is built as a component.
     *
     * @return void
     */
    public function testEnumShapeIsBuiltWhenNotReferencedAsAnEnum(): void
    {
        $claimed = [];

        $schemas = $this->build([SelfDescribingPlan::class], [UserStatus::class], $claimed);

        self::assertSame(['SelfDescribingPlan' => ['title' => 'Self Describing Plan', ...SelfDescribingPlan::schema()]], $schemas);
        self::assertSame(['SelfDescribingPlan' => SelfDescribingPlan::class], $claimed);
    }

    /**
     * Test that an enum shape also referenced as an enum fails loud.
     *
     * @return void
     */
    public function testEnumShapeReferencedAsAnEnumFailsLoud(): void
    {
        $claimed = [];

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "SelfDescribingPlan" is derived by [%s] both as an enum and as a'
                . ' #[ResponseSchema] shape. Declare the response shape on a class that is not an enum.',
            SelfDescribingPlan::class,
        ));

        $this->build([WidgetShape::class, SelfDescribingPlan::class], [UserStatus::class, SelfDescribingPlan::class], $claimed);
    }

    /**
     * Test that the classes a schema references are resolved and each shape
     * among them built in turn.
     *
     * @return void
     */
    public function testReferencedClassesAreBuiltTransitively(): void
    {
        ConfigurableShape::$schema = ['type' => 'object', 'properties' => [
            'status' => SchemaReference::to(UserStatus::class),
            'user'   => SchemaReference::to(UserResource::class),
            'widget' => SchemaReference::to(WidgetShape::class),
        ]];

        $claimed = [];

        self::assertSame([
            'ConfigurableShape' => ['title' => 'Configurable Shape', 'type' => 'object', 'properties' => [
                'status' => ['$ref' => '#/components/schemas/UserStatus'],
                'user'   => ['$ref' => '#/components/schemas/User'],
                'widget' => ['$ref' => '#/components/schemas/WidgetShape'],
            ]],
            'WidgetShape' => ['title' => 'Widget Shape', ...WidgetShape::schema()],
        ], $this->build([ConfigurableShape::class], [], $claimed));
        self::assertSame(['ConfigurableShape' => ConfigurableShape::class, 'WidgetShape' => WidgetShape::class], $claimed);
        self::assertSame([UserStatus::class], $this->enums->classes());
    }

    /**
     * Test that a shape referencing itself, or two referencing each other,
     * build one component each.
     *
     * @return void
     */
    public function testSelfAndMutualReferencesBuildOneComponentEach(): void
    {
        $self  = SchemaReference::to(ConfigurableShape::class);
        $other = SchemaReference::to(OtherConfigurableShape::class);

        ConfigurableShape::$schema      = ['type' => 'array', 'items' => $self, 'not' => $other];
        OtherConfigurableShape::$schema = ['not' => $self];

        $claimed = [];

        self::assertSame([
            'ConfigurableShape' => [
                'title' => 'Configurable Shape',
                'type'  => 'array',
                'items' => ['$ref' => '#/components/schemas/ConfigurableShape'],
                'not'   => ['$ref' => '#/components/schemas/OtherConfigurableShape'],
            ],
            'OtherConfigurableShape' => ['title' => 'Other Configurable Shape', 'not' => ['$ref' => '#/components/schemas/ConfigurableShape']],
        ], $this->build([ConfigurableShape::class], [], $claimed));
    }

    /**
     * Test that a shape reached through a reference claims its name as a
     * declared shape does.
     *
     * @return void
     */
    public function testReferencedShapeTakingAReservedNameFailsLoud(): void
    {
        ConfigurableShape::$schema = ['not' => SchemaReference::to(UserNamedShape::class)];

        $claimed = ['User' => UserResource::class];

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "User" is derived by both [%s] and [%s].'
                . ' Disambiguate one with the #[SchemaName] attribute.',
            UserResource::class,
            UserNamedShape::class,
        ));

        $this->build([ConfigurableShape::class], [], $claimed);
    }

    /**
     * Provide references to an enum shape that resolve as the enum.
     *
     * @return iterable<string, array{0: \SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference}>
     */
    public static function enumReferenceProvider(): iterable
    {
        yield 'every case' => [SchemaReference::to(SelfDescribingPlan::class)->only(SelfDescribingPlan::FREE)];
        yield 'narrowed' => [SchemaReference::to(SelfDescribingPlan::class)->except(SelfDescribingPlan::FREE)];
    }

    /**
     * Test that an enum shape a later shape references as an enum fails loud.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference  $reference
     * @return void
     */
    #[DataProvider('enumReferenceProvider')]
    public function testEnumShapeReferencedAsAnEnumByALaterShapeFailsLoud(SchemaReference $reference): void
    {
        ConfigurableShape::$schema = ['not' => $reference];

        $claimed = [];

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "SelfDescribingPlan" is derived by [%s] both as an enum and as a'
                . ' #[ResponseSchema] shape. Declare the response shape on a class that is not an enum.',
            SelfDescribingPlan::class,
        ));

        $this->build([SelfDescribingPlan::class, ConfigurableShape::class], [], $claimed);
    }

    /**
     * Build the schemas of the classes with the enums referenced, resolving
     * against a catalogue mapping the user to its resource.
     *
     * @param  list<class-string<\SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema>>  $classes
     * @param  list<class-string<\UnitEnum>>  $enums
     * @param  array<string, string>  $claimed
     * @return array<string, array<string, mixed>>
     */
    private function build(array $classes, array $enums, array &$claimed): array
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([User::class => UserResource::class]);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of([User::class => UserResource::class]));

        $shapes = new DefinedSchemaRegistry;

        array_map($shapes->register(...), $classes);
        array_map($this->enums->register(...), $enums);

        $references = new SchemaReferenceResolver(new ClassSchemaResolver($catalogue, $shapes), $this->enums);

        return (new DefinedSchemaBuilder($references, $shapes, $this->enums))->build($claimed);
    }
}
