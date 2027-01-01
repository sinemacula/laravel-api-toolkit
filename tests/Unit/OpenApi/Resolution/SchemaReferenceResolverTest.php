<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Fixtures\Enums\Alternate\Tier;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\SelfDescribingPlan;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\CustomNamedResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the resolver of the classes a DefinesSchema schema references.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(SchemaReferenceResolver::class)]
final class SchemaReferenceResolverTest extends TestCase
{
    /** The path prefix under which component schemas are referenced */
    private const string PREFIX = '#/components/schemas/';

    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry The registry the resolver registers shapes in */
    private DefinedSchemaRegistry $shapes;

    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry The registry the resolver registers enums in */
    private EnumSchemaRegistry $enums;

    /** @var \SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver The resolver under test */
    private SchemaReferenceResolver $resolver;

    /**
     * Build the resolver over a catalogue mapping the user and organization
     * models to their resources.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([User::class => UserResource::class, Organization::class => CustomNamedResource::class]);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of([User::class => UserResource::class, Organization::class => CustomNamedResource::class]));

        $this->shapes   = new DefinedSchemaRegistry;
        $this->enums    = new EnumSchemaRegistry;
        $this->resolver = new SchemaReferenceResolver(new ClassSchemaResolver($catalogue, $this->shapes), $this->enums);
    }

    /**
     * Test that a string-backed, an int-backed and a pure enum each resolve to
     * their registered component.
     *
     * @return void
     */
    public function testEnumResolvesToItsRegisteredComponent(): void
    {
        self::assertSame(
            ['status' => ['$ref' => self::PREFIX . 'UserStatus'], 'magnitude' => ['$ref' => self::PREFIX . 'Magnitude'], 'platform' => ['$ref' => self::PREFIX . 'Platform']],
            $this->resolver->resolve([
                'status'    => SchemaReference::to(UserStatus::class),
                'magnitude' => SchemaReference::to(Magnitude::class),
                'platform'  => SchemaReference::to(Platform::class),
            ], WidgetShape::class),
        );
        self::assertSame([UserStatus::class, Magnitude::class, Platform::class], $this->enums->classes());
        self::assertSame([], $this->shapes->classes());
    }

    /**
     * Test that a registered resource resolves to its component, registering
     * nothing.
     *
     * @return void
     */
    public function testRegisteredResourceResolvesToItsComponent(): void
    {
        self::assertSame(['user' => ['$ref' => self::PREFIX . 'User']], $this->resolver->resolve(['user' => SchemaReference::to(UserResource::class)], WidgetShape::class));
        self::assertSame([], $this->shapes->classes());
        self::assertSame([], $this->enums->classes());
    }

    /**
     * Test that a DefinesSchema resolves to its component and is registered.
     *
     * @return void
     */
    public function testDefinesSchemaResolvesToItsRegisteredComponent(): void
    {
        self::assertSame(['$ref' => self::PREFIX . 'WidgetShape'], $this->resolver->resolve(['widget' => SchemaReference::to(WidgetShape::class)], WidgetShape::class)['widget']);
        self::assertSame([WidgetShape::class], $this->shapes->classes());
        self::assertSame([], $this->enums->classes());
    }

    /**
     * Test that a #[SchemaName] on a resource, a DefinesSchema or an enum names
     * the reference.
     *
     * @return void
     */
    public function testSchemaNameNamesTheReference(): void
    {
        self::assertSame(
            ['resource' => ['$ref' => self::PREFIX . 'CustomName'], 'shape' => ['$ref' => self::PREFIX . 'MfaChallenge'], 'enum' => ['$ref' => self::PREFIX . 'AlternateTier']],
            $this->resolver->resolve([
                'resource' => SchemaReference::to(CustomNamedResource::class),
                'shape'    => SchemaReference::to(MfaChallengeShape::class),
                'enum'     => SchemaReference::to(Tier::class),
            ], WidgetShape::class),
        );
    }

    /**
     * Test that references at any depth are replaced and every other value of
     * the fragment kept in place.
     *
     * @return void
     */
    public function testReferencesAtAnyDepthAreReplacedInPlace(): void
    {
        $resolved = $this->resolver->resolve([
            'type'       => 'object',
            'properties' => [
                'status' => SchemaReference::to(UserStatus::class),
                'tags'   => ['type' => 'array', 'items' => SchemaReference::to(WidgetShape::class), 'minItems' => 1],
                'either' => ['allOf' => [SchemaReference::to(UserResource::class), ['required' => ['id']]], 'description' => 'Either.'],
                'map'    => ['type' => 'object', 'additionalProperties' => SchemaReference::to(Magnitude::class)],
            ],
            'required' => ['status'],
        ], WidgetShape::class);

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'status' => ['$ref' => self::PREFIX . 'UserStatus'],
                'tags'   => ['type' => 'array', 'items' => ['$ref' => self::PREFIX . 'WidgetShape'], 'minItems' => 1],
                'either' => ['allOf' => [['$ref' => self::PREFIX . 'User'], ['required' => ['id']]], 'description' => 'Either.'],
                'map'    => ['type' => 'object', 'additionalProperties' => ['$ref' => self::PREFIX . 'Magnitude']],
            ],
            'required' => ['status'],
        ], $resolved);
    }

    /**
     * Test that a fragment without references, a hand-written $ref included, is
     * returned as given.
     *
     * @return void
     */
    public function testFragmentWithoutReferencesIsReturnedAsGiven(): void
    {
        $fragment = ['type' => 'object', 'properties' => ['status' => ['$ref' => self::PREFIX . 'Status'], 'count' => ['type' => 'integer', 'enum' => [1, '1']]]];

        self::assertSame($fragment, $this->resolver->resolve($fragment, WidgetShape::class));
        self::assertSame([], $this->enums->classes());
    }

    /**
     * Test that an enum narrowed to some of its cases references its registered
     * component beside their values.
     *
     * @return void
     */
    public function testNarrowedEnumReferencesItsComponentBesideItsAcceptedValues(): void
    {
        self::assertSame(
            [
                'status'    => ['$ref' => self::PREFIX . 'UserStatus', 'enum' => ['active', 'banned']],
                'magnitude' => ['$ref' => self::PREFIX . 'Magnitude', 'enum' => [0, -3]],
                'platform'  => ['$ref' => self::PREFIX . 'Platform', 'enum' => ['mobile_app']],
            ],
            $this->resolver->resolve([
                'status'    => SchemaReference::to(UserStatus::class)->except(UserStatus::INACTIVE),
                'magnitude' => SchemaReference::to(Magnitude::class)->only([Magnitude::NEGATIVE, Magnitude::ZERO]),
                'platform'  => SchemaReference::to(Platform::class)->only(Platform::MOBILE_APP),
            ], WidgetShape::class),
        );
        self::assertSame([UserStatus::class, Magnitude::class, Platform::class], $this->enums->classes());
    }

    /**
     * Test that an enum narrowed to every case resolves to its registered
     * component, and one narrowed to none lists no value beside it.
     *
     * @return void
     */
    public function testEnumNarrowedToEveryCaseResolvesToItsComponent(): void
    {
        $resolved = $this->resolver->resolve([
            'every' => SchemaReference::to(UserStatus::class)->only(UserStatus::cases()),
            'none'  => SchemaReference::to(Platform::class)->except(Platform::cases()),
        ], WidgetShape::class);

        self::assertSame(['every' => ['$ref' => self::PREFIX . 'UserStatus'], 'none' => ['$ref' => self::PREFIX . 'Platform', 'enum' => []]], $resolved);
        self::assertSame([UserStatus::class, Platform::class], $this->enums->classes());
    }

    /**
     * Test that an enum implementing DefinesSchema resolves as a shape, unless
     * narrowed, when it resolves as an enum.
     *
     * @return void
     */
    public function testEnumShapeResolvesAsAShapeUnlessNarrowed(): void
    {
        $plan = SchemaReference::to(SelfDescribingPlan::class);

        self::assertSame(['plan' => ['$ref' => self::PREFIX . 'SelfDescribingPlan']], $this->resolver->resolve(['plan' => $plan], WidgetShape::class));
        self::assertSame([SelfDescribingPlan::class], $this->shapes->classes());
        self::assertSame([], $this->enums->classes());

        $this->shapes->reset();

        self::assertSame(
            ['none' => ['$ref' => self::PREFIX . 'SelfDescribingPlan', 'enum' => []], 'every' => ['$ref' => self::PREFIX . 'SelfDescribingPlan']],
            $this->resolver->resolve([
                'none'  => $plan->except(SelfDescribingPlan::FREE),
                'every' => $plan->only(SelfDescribingPlan::FREE),
            ], WidgetShape::class),
        );
        self::assertSame([], $this->shapes->classes());
        self::assertSame([SelfDescribingPlan::class], $this->enums->classes());
    }

    /**
     * Test that a reference to an unregistered resource fails, naming the owner
     * and the class.
     *
     * @return void
     */
    public function testUnregisteredResourceFails(): void
    {
        $this->expectException(SchemaReferenceException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of [%s] references [%s], which is neither a registered resource, a DefinesSchema nor an enum.',
            WidgetShape::class,
            PostResource::class,
        ));

        $this->resolver->resolve(['properties' => ['post' => SchemaReference::to(PostResource::class)]], WidgetShape::class);
    }

    /**
     * Test that a reference to a plain class fails, naming the owner and the
     * class.
     *
     * @return void
     */
    public function testPlainClassFails(): void
    {
        $this->expectException(SchemaReferenceException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of [%s] references [%s], which is neither a registered resource, a DefinesSchema nor an enum.',
            MfaChallengeShape::class,
            User::class,
        ));

        $this->resolver->resolve(['user' => SchemaReference::to(User::class)], MfaChallengeShape::class);
    }
}
