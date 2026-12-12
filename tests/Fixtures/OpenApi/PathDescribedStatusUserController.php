<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Models\User;

/**
 * Fixture resource controller describing its success responses.
 *
 * The show declares its derived 200 just to describe it, and the update moves
 * to a described 202.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(User::class)]
final class PathDescribedStatusUserController extends AuthorizedController
{
    /**
     * Show a resource, describing its derived status.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::OK, 'The user as last saved.')]
    public function show(): void {}

    /**
     * Update a resource, answering before the change is applied.
     *
     * @return void
     */
    #[ResponseStatus(HttpStatus::ACCEPTED, 'The change was queued.')]
    public function update(): void {}
}
