<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Fixtures\Enums\VerificationMethod;
use Tests\Fixtures\Resources\UserResource;

/**
 * Fixture shape referencing an enum, a resource and another shape by class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ReferencingShape implements DefinesSchema
{
    /**
     * Return the JSON-Schema fragment describing the referencing shape.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function schema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'method'  => SchemaReference::to(VerificationMethod::class),
                'choices' => ['type' => 'array', 'items' => SchemaReference::to(VerificationMethod::class)->except(VerificationMethod::EMAIL)],
                'widget'  => SchemaReference::to(WidgetShape::class),
                'user'    => SchemaReference::to(UserResource::class),
                'owner'   => ['$ref' => '#/components/schemas/User'],
            ],
            'required' => ['method', 'choices', 'widget'],
        ];
    }
}
