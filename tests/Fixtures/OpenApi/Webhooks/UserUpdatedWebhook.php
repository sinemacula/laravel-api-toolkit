<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\Resources\UserResource;

/**
 * Declares a webhook carrying a user resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Webhook('user.updated', UserResource::class, summary: 'A user was updated')]
final class UserUpdatedWebhook {}
