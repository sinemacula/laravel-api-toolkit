<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;

/**
 * Declares a webhook with an inline payload, sent since a later version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Webhook(
    'invoice.payment_failed',
    ['type' => 'object', 'properties' => ['invoice' => ['type' => 'string', 'examples' => ['inv_1']]], 'required' => ['invoice']],
    since: '2027-01-01',
)]
final class PaymentFailedWebhook {}
