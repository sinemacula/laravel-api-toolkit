<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Repositories\ArticleRepository;
use Tests\Fixtures\Resources\HeaderGatedArticleResource;

/**
 * Fixture authorized controller showing the articles nested under a user,
 * trashed ones included where the query asks for them.
 *
 * The article is read through the query rather than bound, since a bound model
 * would answer a trashed one as missing before the action runs.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(User::class)]
final class UserArticleController extends AuthorizedController
{
    /**
     * Show one of the user's articles.
     *
     * @param  \Tests\Fixtures\Models\User  $user
     * @param  string  $article
     * @param  \Tests\Fixtures\Repositories\ArticleRepository  $articles
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ResponseSchema(HeaderGatedArticleResource::class)]
    public function show(User $user, string $article, ArticleRepository $articles): Response
    {
        // @phpstan-ignore staticMethod.dynamicCall
        $found = $articles->usingResource(HeaderGatedArticleResource::class)
            ->withApiCriteria()
            ->scopeById($article)
            ->scopeById($user->id, 'user_id')
            ->firstOrFail();

        return $this->respondWithItem(new HeaderGatedArticleResource($found, loadMissing: true));
    }
}
