<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Models\User;

/**
 * Fixture resource controller whose actions answer with no content.
 *
 * The index and the destroy answer 204, the show and the store 205.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(User::class)]
final class PathNoContentUserController extends AuthorizedController
{
    /**
     * List the resources, answering with no content.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::NO_CONTENT)]
    public function index(): void {}

    /**
     * Show a resource, answering with reset content.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::RESET_CONTENT)]
    public function show(): void {}

    /**
     * Create a resource, answering with reset content.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::RESET_CONTENT)]
    public function store(): void {}

    /**
     * Delete a resource, declaring its default status.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::NO_CONTENT)]
    public function destroy(): void {}
}
