<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use Tests\Concerns\BuildsDocumentedRoutes;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;

/**
 * Tests for a documented webhook.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DocumentedWebhook::class)]
final class DocumentedWebhookTest extends TestCase
{
    use BuildsDocumentedRoutes;

    /**
     * Test that the label names the webhook and the class declaring it.
     *
     * @return void
     */
    public function testLabelNamesTheWebhookAndItsClass(): void
    {
        self::assertSame('webhook user.updated (' . UserUpdatedWebhook::class . ')', self::documentedWebhook('user.updated')->label());
    }
}
