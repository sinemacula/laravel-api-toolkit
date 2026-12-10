<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\NotDocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\Resources\TaggedArticleResource;

/**
 * Declares a webhook carrying an article, with a declared example of its body,
 * kept out of the internal audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Webhook('article.published', TaggedArticleResource::class, summary: 'An article was published')]
#[RequestExample('published', 'webhooks/article-published.json')]
#[NotDocumentedIn('internal')]
final class ArticlePublishedWebhook {}
