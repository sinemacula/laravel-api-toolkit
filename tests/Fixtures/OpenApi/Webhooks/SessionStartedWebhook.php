<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Attributes\NotDocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\Tag;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\SignedInShape;

/**
 * Declares a tagged webhook carrying one of two shapes, kept out of the
 * internal audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[NotDocumentedIn('internal')]
#[Tag('Sessions')]
#[Webhook('session.started', [SignedInShape::class, MfaChallengeShape::class], id: 'sessionStarted')]
final class SessionStartedWebhook {}
