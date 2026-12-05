<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Resources\FilterableUserResource;
use Tests\Fixtures\Resources\PostResource;

/**
 * Fixture change from the older contract, where posts had a headline, users a
 * summary of their name and headlines, pages a pagination envelope and errors a
 * string code, validation answering 400.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DowngradePostHeadline extends VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'Posts have a title, users no summary, pages a meta envelope and errors an integer code.';
    }

    /**
     * List the operations whose responses and errors the change reshapes.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return ['users.index', 'users.store'];
    }

    /**
     * List the resources the change downgrades.
     *
     * @return list<class-string>
     */
    #[\Override]
    public function schemas(): array
    {
        return [PostResource::class, FilterableUserResource::class];
    }

    /**
     * Rename a post's title to headline, and summarise a user from the name and
     * posts the newer changes left.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  $node
     * @return void
     */
    #[\Override]
    public function downgradeResource(ResourceNode $node): void
    {
        if ($node->schema() === PostResource::class) {
            $node->rename('title', 'headline');

            return;
        }

        $posts     = $node->get('posts', []);
        $headlines = array_map(static fn (mixed $post): mixed => $post instanceof ResourceNode ? $post->get('headline') : null, is_array($posts) ? $posts : []);

        $node->set('summary', [$node->get('full_name'), ...$headlines]);
    }

    /**
     * Move a page's meta to the pagination envelope.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse  $response
     * @return void
     */
    #[\Override]
    public function downgradeResponse(VersionedResponse $response): void
    {
        if (!$response->has('meta.total')) {
            return;
        }

        $response->set('pagination', $response->get('meta'));
        $response->remove('meta');
    }

    /**
     * Render the code as a string, and validation as a bad request.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedError  $error
     * @return void
     */
    #[\Override]
    public function downgradeError(VersionedError $error): void
    {
        $error->setCode((string) $error->code());

        if ($error->status() !== 422) {
            return;
        }

        $error->setStatus(400);
    }
}
