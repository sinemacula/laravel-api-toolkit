<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldDescriptions;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Fixture rules source describing its fields, one validated by a rule object
 * describing its schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DescribedRequestInput implements DefinesFieldDescriptions, DefinesInputSchema
{
    /**
     * Return the Laravel validation rules for the request.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return [
            'endpoint'       => ['required', 'string', new HttpsUrl],
            'active'         => ['boolean'],
            'headers'        => ['array'],
            'headers.*.name' => ['required', 'string'],
        ];
    }

    /**
     * Return the field descriptions keyed by rules key.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function fieldDescriptions(): array
    {
        return [
            'endpoint'       => 'The URL deliveries are posted to.',
            'active'         => 'Whether deliveries are sent.',
            'headers'        => 'The headers each delivery carries.',
            'headers.*.name' => 'The name of the header.',
        ];
    }
}
