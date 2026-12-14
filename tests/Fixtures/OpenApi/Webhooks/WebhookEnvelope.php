<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;

/**
 * Describes the closed envelope every webhook body shares.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class WebhookEnvelope implements DefinesSchema
{
    /**
     * Return the JSON-Schema fragment describing the envelope.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function schema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'   => ['type' => 'string', 'examples' => ['evt_1']],
                'type' => ['type' => 'string', 'description' => 'The event the request reports.'],
                'data' => ['description' => 'The resource the event happened to.'],
            ],
            'required'             => ['id', 'type', 'data'],
            'additionalProperties' => false,
        ];
    }
}
