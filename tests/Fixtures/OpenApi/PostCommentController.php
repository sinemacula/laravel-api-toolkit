<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Resources\CommentResource;

/**
 * Fixture authorized controller answering with the comments nested under a
 * post.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Post::class)]
final class PostCommentController extends AuthorizedController
{
    /**
     * Show one of the post's comments.
     *
     * @return void
     */
    #[ResponseSchema(CommentResource::class)]
    public function show(): void {}

    /**
     * Comment on the post.
     *
     * @return void
     */
    #[ResponseSchema(CommentResource::class)]
    public function store(): void {}

    /**
     * Update one of the post's comments.
     *
     * @return void
     */
    #[ResponseSchema(CommentResource::class)]
    public function update(): void {}

    /**
     * Publish one of the post's comments.
     *
     * @return void
     */
    #[ResponseSchema(CommentResource::class)]
    public function publish(): void {}
}
