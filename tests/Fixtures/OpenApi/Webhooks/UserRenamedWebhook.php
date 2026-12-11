<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\Resources\FilterableUserResource;

/**
 * Declares a webhook carrying a user, which a newer version no longer sends.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Webhook('user.renamed', FilterableUserResource::class, summary: 'A user was renamed')]
final class UserRenamedWebhook {}
