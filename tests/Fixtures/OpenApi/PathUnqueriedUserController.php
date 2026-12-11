<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\UserResource;

/**
 * Fixture resource controller whose index lists its own resource without
 * reading the request's query.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(User::class)]
final class PathUnqueriedUserController extends AuthorizedController
{
    /**
     * List the resources without reading the query.
     *
     * @return void
     */
    #[ResponseSchema(UserResource::class, collection: true, queryable: false)]
    public function index(): void {}
}
