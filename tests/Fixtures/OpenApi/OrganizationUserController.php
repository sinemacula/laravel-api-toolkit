<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Contracts\Database\Eloquent\Builder;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Repositories\UserRepository;
use Tests\Fixtures\Resources\UserResource;

/**
 * Fixture authorized controller listing the users nested under an organization
 * through the request's query.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Organization::class)]
final class OrganizationUserController extends AuthorizedController
{
    /**
     * List the organization's users the query selects.
     *
     * @param  \Tests\Fixtures\Models\Organization  $organization
     * @param  \Tests\Fixtures\Repositories\UserRepository  $users
     * @return \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection
     *
     * @throws \Throwable
     */
    #[ResponseSchema(UserResource::class, collection: true)]
    public function index(Organization $organization, UserRepository $users): ApiResourceCollection
    {
        $members = $users->withApiCriteria()->addScope(static function (Builder $query) use ($organization): void {
            $query->where('organization_id', $organization->getKey());
        });

        return new ApiResourceCollection($members->paginate(), UserResource::class);
    }
}
