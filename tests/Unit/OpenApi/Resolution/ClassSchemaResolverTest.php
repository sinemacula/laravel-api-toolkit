<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Fixtures\Enums\SelfDescribingPlan;
use Tests\Fixtures\Enums\TicketPriority;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\ConfigurableShape;
use Tests\Fixtures\OpenApi\IntegerVersionShape;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\OtherConfigurableShape;
use Tests\Fixtures\OpenApi\PendingSignInShape;
use Tests\Fixtures\OpenApi\SessionStartedShape;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\OpenApi\StringVersionShape;
use Tests\Fixtures\OpenApi\TokenRefreshedShape;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the class schema resolver.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ClassSchemaResolver::class)]
final class ClassSchemaResolverTest extends TestCase
{
    /** The path prefix under which component schemas are referenced */
    private const string PREFIX = '#/components/schemas/';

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
     * Test that a registered resource resolves to its component reference and
     * registers nothing.
     *
     * @return void
     */
    public function testRegisteredResourceResolvesToItsReference(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertSame(['$ref' => self::PREFIX . 'User'], $this->resolver($registry)->schemaFor([UserResource::class]));
        self::assertSame([], $registry->classes());
    }

    /**
     * Test that a DefinesSchema class, an enum included, resolves to its
     * component reference and is registered for export.
     *
     * @return void
     */
    public function testSelfDescribingClassResolvesToItsReferenceAndIsRegistered(): void
    {
        $registry = new DefinedSchemaRegistry;
        $resolver = $this->resolver($registry);

        self::assertSame(['$ref' => self::PREFIX . 'WidgetShape'], $resolver->schemaFor([WidgetShape::class]));
        self::assertSame(['$ref' => self::PREFIX . 'SelfDescribingPlan'], $resolver->schemaFor([SelfDescribingPlan::class]));
        self::assertSame([WidgetShape::class, SelfDescribingPlan::class], $registry->classes());
    }

    /**
     * Test that a plain class or an unregistered resource resolves to null.
     *
     * @return void
     */
    public function testIndescribableClassResolvesToNull(): void
    {
        $registry = new DefinedSchemaRegistry;
        $resolver = $this->resolver($registry);

        self::assertNull($resolver->schemaFor([User::class]));
        self::assertNull($resolver->schemaFor([PostResource::class]));
        self::assertSame([], $registry->classes());
    }

    /**
     * Test that two shapes resolve to a discriminated oneOf of their references
     * in declared order.
     *
     * @return void
     */
    public function testUnionOfShapesResolvesToDiscriminatedOneOfInDeclaredOrder(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertSame($this->signInUnion(), $this->resolver($registry)->schemaFor([SignedInShape::class, PendingSignInShape::class]));
        self::assertSame([SignedInShape::class, PendingSignInShape::class], $registry->classes());
    }

    /**
     * Test that a resource and shape union references both components, with no
     * discriminator.
     *
     * @return void
     */
    public function testUnionOfResourceAndShapeReferencesBothComponents(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertSame($this->union(['User', 'SignedInShape']), $this->resolver($registry)->schemaFor([UserResource::class, SignedInShape::class]));
        self::assertSame([SignedInShape::class], $registry->classes());
    }

    /**
     * Test that a union naming one class twice collapses to the bare reference.
     *
     * @return void
     */
    public function testDuplicatedMemberCollapsesToBareReference(): void
    {
        self::assertSame(['$ref' => self::PREFIX . 'User'], $this->resolver()->schemaFor([UserResource::class, UserResource::class]));
    }

    /**
     * Test that a repeated member keeps its first position and does not end the
     * union.
     *
     * @return void
     */
    public function testRepeatedMemberKeepsItsFirstPosition(): void
    {
        $registry = new DefinedSchemaRegistry;
        $resolver = $this->resolver($registry);

        self::assertSame($this->signInUnion(), $resolver->schemaFor([SignedInShape::class, PendingSignInShape::class, SignedInShape::class]));
        self::assertSame($this->signInUnion(), $resolver->schemaFor([SignedInShape::class, SignedInShape::class, PendingSignInShape::class]));
        self::assertSame([SignedInShape::class, PendingSignInShape::class], $registry->classes());
    }

    /**
     * Test that classes describing one fragment collapse to the first class's
     * reference.
     *
     * @return void
     */
    public function testDistinctClassesWithEqualFragmentsCollapseToTheFirst(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertSame(['$ref' => self::PREFIX . 'SignedInShape'], $this->resolver($registry)->schemaFor([SignedInShape::class, SessionStartedShape::class]));
        self::assertSame([SignedInShape::class], $registry->classes());
    }

    /**
     * Test that fragments differing only in a constant's type stay distinct
     * members.
     *
     * @return void
     */
    public function testLooselyEqualFragmentsStayDistinctMembers(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertSame(
            $this->union(['IntegerVersionShape', 'StringVersionShape']),
            $this->resolver($registry)->schemaFor([IntegerVersionShape::class, StringVersionShape::class]),
        );
        self::assertSame([IntegerVersionShape::class, StringVersionShape::class], $registry->classes());
    }

    /**
     * Test that distinct shapes whose fragments hold equal references collapse
     * to the first.
     *
     * @return void
     */
    public function testFragmentsHoldingEqualReferencesCollapseToTheFirst(): void
    {
        ConfigurableShape::$schema      = ['type' => 'object', 'properties' => ['status' => SchemaReference::to(UserStatus::class)->only(UserStatus::ACTIVE)]];
        OtherConfigurableShape::$schema = ['type' => 'object', 'properties' => ['status' => SchemaReference::to(UserStatus::class)->only([UserStatus::ACTIVE])]];

        $registry = new DefinedSchemaRegistry;

        self::assertSame(['$ref' => self::PREFIX . 'ConfigurableShape'], $this->resolver($registry)->schemaFor([ConfigurableShape::class, OtherConfigurableShape::class]));
        self::assertSame([ConfigurableShape::class], $registry->classes());
    }

    /**
     * Provide pairs of fragments that differ in a reference, or in where one
     * stands.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function distinctReferenceFragments(): iterable
    {
        $status = SchemaReference::to(UserStatus::class);

        yield 'other enum' => [['not' => $status], ['not' => SchemaReference::to(TicketPriority::class)]];
        yield 'other cases' => [['not' => $status->only(UserStatus::ACTIVE)], ['not' => $status->only(UserStatus::BANNED)]];
        yield 'narrowed and not' => [['not' => $status], ['not' => $status->except([UserStatus::BANNED])]];
        yield 'literal after reference' => [['not' => $status], ['not' => ['$ref' => self::PREFIX . 'UserStatus']]];
        yield 'reference after literal' => [['not' => ['$ref' => self::PREFIX . 'UserStatus']], ['not' => $status]];
        yield 'key order' => [['not' => $status, 'items' => $status], ['items' => $status, 'not' => $status]];
    }

    /**
     * Test that fragments differing in a reference stay distinct members.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @return void
     */
    #[DataProvider('distinctReferenceFragments')]
    public function testFragmentsDifferingInAReferenceStayDistinctMembers(array $first, array $second): void
    {
        ConfigurableShape::$schema      = $first;
        OtherConfigurableShape::$schema = $second;

        self::assertSame(
            $this->union(['ConfigurableShape', 'OtherConfigurableShape']),
            $this->resolver()->schemaFor([ConfigurableShape::class, OtherConfigurableShape::class]),
        );
    }

    /**
     * Test that a #[SchemaName] override names the member's reference and
     * mapping.
     *
     * @return void
     */
    public function testSchemaNameOverrideNamesTheMemberReference(): void
    {
        self::assertSame(
            $this->union(['SignedInShape', 'MfaChallenge'], 'status', ['signed_in' => 'SignedInShape', 'mfa_required' => 'MfaChallenge']),
            $this->resolver()->schemaFor([SignedInShape::class, MfaChallengeShape::class]),
        );
    }

    /**
     * Test that members sharing their constant, or a first member pinning
     * nothing, leave the union undiscriminated.
     *
     * @return void
     */
    public function testUnionIsUndiscriminatedWhenItsMembersPinNoDistinctValue(): void
    {
        $resolver = $this->resolver();

        self::assertSame($this->union(['SignedInShape', 'TokenRefreshedShape']), $resolver->schemaFor([SignedInShape::class, TokenRefreshedShape::class]));
        self::assertSame($this->union(['WidgetShape', 'SignedInShape']), $resolver->schemaFor([WidgetShape::class, SignedInShape::class]));
    }

    /**
     * Test that a union of API resources is discriminated on their type, unless
     * one declares none.
     *
     * @return void
     */
    public function testResourceUnionIsDiscriminatedOnTheResourceType(): void
    {
        $resolver = $this->resolver();

        self::assertSame(
            $this->union(['User', 'Organization'], '_type', ['users' => 'User', 'organizations' => 'Organization']),
            $resolver->schemaFor([UserResource::class, OrganizationResource::class]),
        );
        self::assertSame($this->union(['User', 'PlainJson']), $resolver->schemaFor([UserResource::class, PlainJsonResource::class]));
    }

    /**
     * Test that a union holding an indescribable class resolves to null as a
     * whole and registers none of its shapes.
     *
     * @return void
     */
    public function testUnionHoldingAnIndescribableClassResolvesToNull(): void
    {
        $registry = new DefinedSchemaRegistry;
        $resolver = $this->resolver($registry);

        self::assertNull($resolver->schemaFor([SignedInShape::class, User::class]));
        self::assertNull($resolver->schemaFor([SignedInShape::class, PostResource::class]));
        self::assertSame([], $registry->classes());
    }

    /**
     * Test that classes describe a shape only when all are describable and one
     * is a DefinesSchema.
     *
     * @return void
     */
    public function testDescribesAShapeOnlyWhenEveryClassResolvesAndOneIsAShape(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->describesShape([WidgetShape::class]));
        self::assertTrue($resolver->describesShape([UserResource::class, SignedInShape::class]));
        self::assertTrue($resolver->describesShape([SignedInShape::class, UserResource::class]));
        self::assertFalse($resolver->describesShape([UserResource::class, OrganizationResource::class]));
        self::assertFalse($resolver->describesShape([SignedInShape::class, User::class]));
        self::assertFalse($resolver->describesShape([]));
    }

    /**
     * Test that only a resource the catalogue maps is registered.
     *
     * @return void
     */
    public function testOnlyAMappedResourceIsRegistered(): void
    {
        $classes = [UserResource::class, PostResource::class, SignedInShape::class];

        self::assertSame([true, false, false], array_map($this->resolver()->isRegisteredResource(...), $classes));
    }

    /**
     * Build the discriminated union of the signed-in and pending shapes.
     *
     * @return array<string, mixed>
     */
    private function signInUnion(): array
    {
        return $this->union(['SignedInShape', 'PendingSignInShape'], 'status', [
            'signed_in' => 'SignedInShape',
            'pending'   => 'PendingSignInShape',
        ]);
    }

    /**
     * Build the expected `oneOf` of the named components, discriminated when a
     * property is given.
     *
     * @param  list<string>  $names
     * @param  string|null  $property
     * @param  array<string, string>  $mapping
     * @return array<string, mixed>
     */
    private function union(array $names, ?string $property = null, array $mapping = []): array
    {
        $union = ['oneOf' => array_map(static fn (string $name): array => ['$ref' => self::PREFIX . $name], $names)];

        if ($property !== null) {
            $union['discriminator'] = [
                'propertyName' => $property,
                'mapping'      => array_map(static fn (string $name): string => self::PREFIX . $name, $mapping),
            ];
        }

        return $union;
    }

    /**
     * Build a resolver whose catalogue maps the user, organization and tag
     * models to their resources.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry  $registry
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver
     */
    private function resolver(DefinedSchemaRegistry $registry = new DefinedSchemaRegistry): ClassSchemaResolver
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Tag::class          => PlainJsonResource::class,
        ]);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of([
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Tag::class          => PlainJsonResource::class,
        ]));

        return new ClassSchemaResolver($catalogue, $registry);
    }
}
