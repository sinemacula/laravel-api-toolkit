<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\Undocumented;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a webhook documented in no audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Undocumented]
#[Webhook('audit.logged', SignedInShape::class)]
final class AuditLoggedWebhook {}
