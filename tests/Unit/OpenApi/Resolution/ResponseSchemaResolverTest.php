<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PendingSignInShape;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\ArticleResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the response-schema resolver.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResponseSchemaResolver::class)]
final class ResponseSchemaResolverTest extends TestCase
{
    /** The path prefix under which component schemas are referenced */
    private const string PREFIX = '#/components/schemas/';

    /**
     * Test that a declared registered resource resolves to its envelope.
     *
     * @return void
     */
    public function testRegisteredResourceResolvesToSingleReference(): void
    {
        $schema = $this->resolver()->resolve(PathResponseSchemaController::class, 'single');

        self::assertSame(
            (new EnvelopeBuilder)->singleEnvelope(self::PREFIX . 'User'),
            $schema,
        );
    }

    /**
     * Test that a declared resource collection resolves to its envelope.
     *
     * @return void
     */
    public function testRegisteredResourceCollectionResolvesToCollectionEnvelope(): void
    {
        $schema = $this->resolver()->resolve(PathResponseSchemaController::class, 'list');

        self::assertSame(
            (new EnvelopeBuilder)->anyCollectionEnvelopeFor(['$ref' => self::PREFIX . 'User']),
            $schema,
        );
    }

    /**
     * Test that a declared DTO references its component under data.
     *
     * @return void
     */
    public function testSelfDescribingClassResolvesToComponentReference(): void
    {
        $registry = new DefinedSchemaRegistry;
        $schema   = $this->resolver($registry)->resolve(PathResponseSchemaController::class, 'widget');

        self::assertNotNull($schema);
        self::assertSame(['$ref' => self::PREFIX . 'WidgetShape'], $schema['properties']['data']);
        self::assertSame([WidgetShape::class], $registry->classes());
    }

    /**
     * Test that a declared DTO collection references its component per item.
     *
     * @return void
     */
    public function testSelfDescribingCollectionReferencesComponentPerItem(): void
    {
        $registry = new DefinedSchemaRegistry;
        $schema   = $this->resolver($registry)->resolve(PathResponseSchemaController::class, 'widgets');

        self::assertSame((new EnvelopeBuilder)->anyCollectionEnvelopeFor(['$ref' => self::PREFIX . 'WidgetShape']), $schema);
        self::assertSame([WidgetShape::class], $registry->classes());
    }

    /**
     * Test that a declared plain class resolves to null.
     *
     * @return void
     */
    public function testPlainClassResolvesToNull(): void
    {
        $registry = new DefinedSchemaRegistry;

        self::assertNull($this->resolver($registry)->resolve(PathResponseSchemaController::class, 'plain'));
        self::assertSame([], $registry->classes());
    }

    /**
     * Test that two declared DTOs resolve to a discriminated oneOf of their
     * references in declared order.
     *
     * @return void
     */
    public function testUnionOfShapesResolvesToDiscriminatedOneOfInDeclaredOrder(): void
    {
        $registry = new DefinedSchemaRegistry;
        $schema   = $this->resolver($registry)->resolve(PathResponseSchemaController::class, 'union');

        self::assertSame((new EnvelopeBuilder)->singleEnvelopeFor($this->signInUnion()), $schema);
        self::assertSame([SignedInShape::class, PendingSignInShape::class], $registry->classes());
    }

    /**
     * Test that a union collection describes each item as one of the shapes.
     *
     * @return void
     */
    public function testCollectionUnionResolvesToItemOneOf(): void
    {
        $registry = new DefinedSchemaRegistry;
        $schema   = $this->resolver($registry)->resolve(PathResponseSchemaController::class, 'unionList');

        self::assertSame((new EnvelopeBuilder)->anyCollectionEnvelopeFor($this->signInUnion()), $schema);
        self::assertSame([SignedInShape::class, PendingSignInShape::class], $registry->classes());
    }

    /**
     * Test that an action carrying no directive resolves to null.
     *
     * @return void
     */
    public function testActionWithoutDirectiveResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathResponseSchemaController::class, 'bare'));
    }

    /**
     * Test that a closure route resolves to null.
     *
     * @return void
     */
    public function testClosureRouteResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(null, 'single'));
    }

    /**
     * Test that a directive declares a body even for an undescribable class.
     *
     * @return void
     */
    public function testDirectiveDeclaresABodyWhetherOrNotItResolves(): void
    {
        self::assertTrue($this->resolver()->declares(PathResponseSchemaController::class, 'widget'));
        self::assertTrue($this->resolver()->declares(PathResponseSchemaController::class, 'plain'));
    }

    /**
     * Test that no directive, or a closure route, declares no body.
     *
     * @return void
     */
    public function testUndeclaredActionDeclaresNoBody(): void
    {
        self::assertFalse($this->resolver()->declares(PathResponseSchemaController::class, 'bare'));
        self::assertFalse($this->resolver()->declares(null, 'widget'));
    }

    /**
     * Test that only a directive marked as a collection declares one.
     *
     * @return void
     */
    public function testOnlyACollectionDirectiveDeclaresACollection(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->declaresCollection(PathResponseSchemaController::class, 'widgets'));
        self::assertTrue($resolver->declaresCollection(PathResponseSchemaController::class, 'unionList'));
        self::assertFalse($resolver->declaresCollection(PathResponseSchemaController::class, 'widget'));
        self::assertFalse($resolver->declaresCollection(PathResponseSchemaController::class, 'bare'));
        self::assertFalse($resolver->declaresCollection(null, 'widgets'));
    }

    /**
     * Test that a directive naming only the resource declares it.
     *
     * @return void
     */
    public function testDirectiveNamingTheResourceAloneInTheShapeDeclaresIt(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->declaresResource(PathResponseSchemaController::class, 'single', UserResource::class, false));
        self::assertTrue($resolver->declaresResource(PathResponseSchemaController::class, 'list', UserResource::class, true));
        self::assertTrue($resolver->declaresResource(PathResponseSchemaController::class, 'duplicated', UserResource::class, false));
    }

    /**
     * Test that a directive declares no resource it names otherwise, or lists
     * without the query.
     *
     * @return void
     */
    public function testDirectiveNamingAnythingElseDoesNotDeclareTheResource(): void
    {
        $resolver = $this->resolver();

        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'single', UserResource::class, true));
        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'list', UserResource::class, false));
        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'mixed', UserResource::class, false));
        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'single', ArticleResource::class, false));
        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'bare', UserResource::class, false));
        self::assertFalse($resolver->declaresResource(null, 'single', UserResource::class, false));
        self::assertFalse($resolver->declaresResource(PathResponseSchemaController::class, 'queryless', UserResource::class, true));
    }

    /**
     * Test that a documented body naming a DefinesSchema shape, alone, in a
     * union or as a collection, declares a shape.
     *
     * @return void
     */
    public function testDocumentedBodyNamingAShapeDeclaresOne(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->declaresShape(PathResponseSchemaController::class, 'widget'));
        self::assertTrue($resolver->declaresShape(PathResponseSchemaController::class, 'widgets'));
        self::assertTrue($resolver->declaresShape(PathResponseSchemaController::class, 'union'));
        self::assertTrue($resolver->declaresShape(PathResponseSchemaController::class, 'mixed'));
    }

    /**
     * Test that a body of resources, an undocumented body, or no body declares
     * no shape.
     *
     * @return void
     */
    public function testBodyWithoutADocumentedShapeDeclaresNone(): void
    {
        $resolver = $this->resolver();

        self::assertFalse($resolver->declaresShape(PathResponseSchemaController::class, 'single'));
        self::assertFalse($resolver->declaresShape(PathResponseSchemaController::class, 'resources'));
        self::assertFalse($resolver->declaresShape(PathResponseSchemaController::class, 'plain'));
        self::assertFalse($resolver->declaresShape(PathResponseSchemaController::class, 'partlyPlain'));
        self::assertFalse($resolver->declaresShape(PathResponseSchemaController::class, 'bare'));
        self::assertFalse($resolver->declaresShape(null, 'widget'));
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
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver
     */
    private function resolver(DefinedSchemaRegistry $registry = new DefinedSchemaRegistry): ResponseSchemaResolver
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

        return new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, $registry), new EnvelopeBuilder);
    }
}
