<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Routing\Controller;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Discovery\Additional\MemberResource;
use Tests\Fixtures\Discovery\Additional\MemberSummaryResource;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Repositories\UserRepository;

/**
 * Serves one model through its canonical resource and an additional one.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class MemberController extends Controller
{
    /**
     * List the members in full.
     *
     * @param  \Tests\Fixtures\Repositories\UserRepository  $users
     * @return \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection
     */
    #[ResponseSchema(MemberResource::class, collection: true)]
    public function index(UserRepository $users): ApiResourceCollection
    {
        return new ApiResourceCollection($users->usingResource(MemberResource::class)->withApiCriteria()->paginate(), MemberResource::class);
    }

    /**
     * List the members in summary.
     *
     * @param  \Tests\Fixtures\Repositories\UserRepository  $users
     * @return \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection
     */
    #[ResponseSchema(MemberSummaryResource::class, collection: true)]
    public function summaries(UserRepository $users): ApiResourceCollection
    {
        return new ApiResourceCollection($users->usingResource(MemberSummaryResource::class)->withApiCriteria()->paginate(), MemberSummaryResource::class);
    }

    /**
     * Show one member in summary.
     *
     * @param  \Tests\Fixtures\Models\User  $user
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ResponseSchema(MemberSummaryResource::class)]
    public function summary(User $user): Response
    {
        return $this->respondWithItem(new MemberSummaryResource($user, loadMissing: true));
    }
}
