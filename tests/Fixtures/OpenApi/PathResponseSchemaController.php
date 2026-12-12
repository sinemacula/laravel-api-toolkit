<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Attributes\DocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\ApiToolkit\OpenApi\Attributes\Undocumented;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Enums\SelfDescribingPlan;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\CappedPageUserResource;
use Tests\Fixtures\Resources\CommentResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;

/**
 * Fixture non-resource controller declaring response bodies.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PathResponseSchemaController
{
    /**
     * Respond with a single registered resource.
     *
     * @return void
     */
    #[ResponseSchema(UserResource::class)]
    public function single(): void {}

    /**
     * Respond with a collection of a registered resource.
     *
     * @return void
     */
    #[ResponseSchema(UserResource::class, collection: true)]
    public function list(): void {}

    /**
     * Respond with a collection of a registered resource built without the
     * request's query.
     *
     * @return void
     */
    #[ResponseSchema(UserResource::class, collection: true, queryable: false)]
    public function queryless(): void {}

    /**
     * Respond with a collection of a registered resource under a declared
     * status.
     *
     * @return void
     */
    #[ResponseSchema(UserResource::class, collection: true)]
    #[ResponseStatus(HttpStatus::PARTIAL_CONTENT)]
    public function partial(): void {}

    /**
     * Respond with a collection of a resource over a soft-deleting model.
     *
     * @return void
     */
    #[ResponseSchema(CommentResource::class, collection: true)]
    public function comments(): void {}

    /**
     * Respond with a collection of a resource with its own page size.
     *
     * @return void
     */
    #[ResponseSchema(CappedPageUserResource::class, collection: true)]
    public function capped(): void {}

    /**
     * Respond with a collection of a registered resource named twice.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, UserResource::class], collection: true)]
    public function duplicatedList(): void {}

    /**
     * Respond with a collection whose items are either of two registered
     * resources.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, OrganizationResource::class], collection: true)]
    public function resourcesList(): void {}

    /**
     * Respond with a collection of a resource absent from the resource map.
     *
     * @return void
     */
    #[ResponseSchema(PostResource::class, collection: true)]
    public function unregisteredList(): void {}

    /**
     * Respond with a self-describing DTO.
     *
     * @return void
     */
    #[ResponseSchema(WidgetShape::class)]
    public function widget(): void {}

    /**
     * Respond with a collection of a self-describing DTO.
     *
     * @return void
     */
    #[ResponseSchema(WidgetShape::class, collection: true)]
    public function widgets(): void {}

    /**
     * Respond with a self-describing DTO referencing other classes.
     *
     * @return void
     */
    #[ResponseSchema(ReferencingShape::class)]
    public function referencing(): void {}

    /**
     * Respond with a self-describing DTO whose component name is numeric.
     *
     * @return void
     */
    #[ResponseSchema(NumericNamedShape::class)]
    public function numeric(): void {}

    /**
     * Respond with a plain class that is neither a resource nor
     * self-describing.
     *
     * @return void
     */
    #[ResponseSchema(User::class)]
    public function plain(): void {}

    /**
     * Respond with an enum that implements DefinesSchema.
     *
     * @return void
     */
    #[ResponseSchema(SelfDescribingPlan::class)]
    public function enum(): void {}

    /**
     * Respond with a resource absent from the resource map.
     *
     * @return void
     */
    #[ResponseSchema(PostResource::class)]
    public function unregistered(): void {}

    /**
     * Respond with either of two self-describing shapes.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, PendingSignInShape::class])]
    public function union(): void {}

    /**
     * Respond with either a registered resource or a self-describing shape.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, SignedInShape::class])]
    public function mixed(): void {}

    /**
     * Respond with a collection whose items are either of two shapes.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, PendingSignInShape::class], collection: true)]
    public function unionList(): void {}

    /**
     * Respond with a registered resource named twice.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, UserResource::class])]
    public function duplicated(): void {}

    /**
     * Respond with a union repeating its first member after the second.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, PendingSignInShape::class, SignedInShape::class])]
    public function repeated(): void {}

    /**
     * Respond with a union repeating its first member before naming another.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, SignedInShape::class, PendingSignInShape::class])]
    public function repeatedBeforeAnother(): void {}

    /**
     * Respond with a union of two distinct classes describing the same shape.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, SessionStartedShape::class])]
    public function equivalent(): void {}

    /**
     * Respond with either of two shapes pinning loosely equal constants.
     *
     * @return void
     */
    #[ResponseSchema([IntegerVersionShape::class, StringVersionShape::class])]
    public function looselyEqual(): void {}

    /**
     * Respond with either a shape or a shape named by #[SchemaName].
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, MfaChallengeShape::class])]
    public function named(): void {}

    /**
     * Respond with either of two shapes pinning one status constant.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, TokenRefreshedShape::class])]
    public function clashing(): void {}

    /**
     * Respond with either of two registered resources.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, OrganizationResource::class])]
    public function resources(): void {}

    /**
     * Respond with either a shape pinning no constant or a pinned shape.
     *
     * @return void
     */
    #[ResponseSchema([WidgetShape::class, SignedInShape::class])]
    public function unpinned(): void {}

    /**
     * Respond with either a registered resource or a plain registered JSON
     * resource.
     *
     * @return void
     */
    #[ResponseSchema([UserResource::class, PlainJsonResource::class])]
    public function plainResource(): void {}

    /**
     * Respond, in the internal audience only, with either of two shapes.
     *
     * @return void
     */
    #[DocumentedIn('internal')]
    #[ResponseSchema([SignedInShape::class, MfaChallengeShape::class])]
    #[Undocumented]
    public function internalUnion(): void {}

    /**
     * Respond with a union whose second member is a plain class.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, User::class])]
    public function partlyPlain(): void {}

    /**
     * Respond with a union whose second member is an unregistered resource.
     *
     * @return void
     */
    #[ResponseSchema([SignedInShape::class, PostResource::class])]
    public function partlyUnregistered(): void {}

    /**
     * Respond without declaring a response body.
     *
     * @return void
     */
    public function bare(): void {}
}
