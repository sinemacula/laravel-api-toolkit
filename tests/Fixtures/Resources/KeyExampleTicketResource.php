<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Resources;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;
use SineMacula\ApiToolkit\Schema\OpenApiFieldSchema;

/**
 * Fixture ticket resource annotating the columns a route can key on.
 *
 * `id`, `serial` and `priority` only annotate their columns, `serial` with a
 * null example beside another; `code` declares a nullable shape with a null
 * example. `reference` transforms its column and `label` is computed.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class KeyExampleTicketResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'key_example_tickets';

    /** @var array<int, string> */
    protected static array $default = ['id'];

    /**
     * Return the resource schema.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public static function schema(): array
    {
        $schema = Field::set(
            Field::scalar('id')->openapi()->example('0b5c7a3e-9f1d-4c2b-8e6a-1d2f3a4b5c6d')->description('The ticket key.')->end(),
            Field::scalar('serial'),
            Field::scalar('priority')->openapi()->example('high')->end(),
            Field::scalar('code'),
            Field::scalar('reference')
                ->transform(static fn ($resource, mixed $value): string => 'REF-' . (is_scalar($value) ? $value : ''))
                ->openapi()->example('REF-1')->end(),
            Field::compute('label', static fn ($resource): string => 'Ticket')->openapi()->example('Ticket')->end(),
        );

        $schema['serial']['openapi'] = new OpenApiFieldSchema(examples: [null, 1042]);
        $schema['code']['openapi']   = new OpenApiFieldSchema(type: 'string', nullable: true, examples: [null, 'A1']);

        return $schema;
    }
}
