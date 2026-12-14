<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\NotDocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a webhook describing its body and its data property, with no
 * declared example, kept out of the internal audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[NotDocumentedIn('internal')]
#[Webhook('webhook.pinged', SignedInShape::class, bodyDescription: 'Sent when a webhook is pinged.', dataDescription: 'A reference to the pinged webhook.')]
final class WebhookPingedWebhook {}
