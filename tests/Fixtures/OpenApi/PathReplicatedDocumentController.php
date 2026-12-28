<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Exceptions\PreconditionFailedException;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use Tests\Fixtures\Models\ReplicatedDocument;

/**
 * Fixture resource controller over a model whose version something else
 * advances.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(ReplicatedDocument::class)]
final class PathReplicatedDocumentController extends AuthorizedController
{
    /**
     * Show a single resource.
     *
     * @return void
     */
    public function show(): void {}

    /**
     * Update a resource the client last read.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\PreconditionFailedException
     */
    public function update(): void
    {
        throw new PreconditionFailedException;
    }
}
