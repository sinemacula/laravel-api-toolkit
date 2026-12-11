<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a webhook whose body example is an Example Object file.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[RequestExample('verified', 'webhooks/user-verified.example.json')]
#[Webhook('user.verified', SignedInShape::class)]
final class UserVerifiedWebhook {}
