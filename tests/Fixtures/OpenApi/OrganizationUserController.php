<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Contracts\Database\Eloquent\Builder;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\Http\Enums\HttpStatus;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Repositories\UserRepository;
use Tests\Fixtures\Resources\UserResource;

/**
 * Fixture authorized controller listing, showing and creating the users nested
 * under an organization through the request's query.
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

    /**
     * Show one of the organization's users.
     *
     * @param  \Tests\Fixtures\Models\Organization  $organization
     * @param  \Tests\Fixtures\Models\User  $user
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ResponseSchema(UserResource::class)]
    public function show(Organization $organization, User $user): Response
    {
        return $this->respondWithItem(new UserResource($user, loadMissing: true));
    }

    /**
     * Create a user in the organization.
     *
     * @param  \Tests\Fixtures\Models\Organization  $organization
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ResponseSchema(UserResource::class)]
    public function store(Organization $organization): Response
    {
        $user = $organization->users()->create(['name' => 'Zed', 'email' => 'zed@example.com']);

        return $this->respondWithItem(new UserResource($user, loadMissing: true), HttpStatus::CREATED);
    }
}
