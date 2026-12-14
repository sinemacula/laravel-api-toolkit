<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldDescriptions;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Fixture rules source describing a field its rules do not declare.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class MisdescribedRequestInput implements DefinesFieldDescriptions, DefinesInputSchema
{
    /**
     * Return the Laravel validation rules for the request.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return DescribedRequestInput::rules();
    }

    /**
     * Return the field descriptions keyed by rules key.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function fieldDescriptions(): array
    {
        return ['secret' => 'The secret deliveries are signed with.'];
    }
}
