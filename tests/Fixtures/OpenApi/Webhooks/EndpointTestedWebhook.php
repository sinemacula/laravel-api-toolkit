<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a webhook sent once to test a receiver, answered by its own
 * responses.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Webhook('endpoint.tested', SignedInShape::class, responses: ['2XX' => 'The receiver is reachable.', 'default' => 'The test failed; it is not retried.'])]
final class EndpointTestedWebhook {}
