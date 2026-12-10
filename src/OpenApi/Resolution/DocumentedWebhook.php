<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;

/**
 * One configured webhook, resolved once and shared by every audience it joins.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DocumentedWebhook
{
    /**
     * Constructor.
     *
     * @param  class-string  $class
     * @param  \SineMacula\ApiToolkit\OpenApi\Attributes\Webhook  $webhook
     * @param  string  $tag
     * @param  string|null  $operationId
     */
    public function __construct(

        /** The class declaring the webhook. */
        public string $class,

        /** The webhook the class declares. */
        public Webhook $webhook,

        /** The tag the webhook is grouped under. */
        public string $tag,

        /** The operationId of the webhook; null while operation ids are off. */
        public ?string $operationId,
    ) {}

    /**
     * Describe the webhook for a failure message.
     *
     * @return string
     */
    public function label(): string
    {
        return sprintf('webhook %s (%s)', $this->webhook->name, $this->class);
    }
}
