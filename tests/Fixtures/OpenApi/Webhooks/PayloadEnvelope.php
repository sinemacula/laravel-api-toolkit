<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Webhooks;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;

/**
 * Describes an envelope whose payload property is not data, beside an ordinary
 * data property.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PayloadEnvelope implements DefinesSchema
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
                'id'      => ['type' => 'string'],
                'type'    => ['type' => 'string', 'description' => 'The event the request reports.'],
                'data'    => ['type' => 'object', 'description' => 'Delivery metadata.'],
                'payload' => ['title' => 'Payload', 'description' => 'The resource the event happened to.', 'type' => 'object'],
            ],
            'required'             => ['id', 'type', 'data', 'payload'],
            'additionalProperties' => false,
        ];
    }
}
