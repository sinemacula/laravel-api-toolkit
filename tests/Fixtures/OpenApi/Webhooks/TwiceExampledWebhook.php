<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a webhook naming one example twice.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[RequestExample('created', 'webhooks/user-created.json')]
#[RequestExample('created', 'webhooks/user-created-again.json')]
#[Webhook('user.signed_in', SignedInShape::class)]
final class TwiceExampledWebhook {}
