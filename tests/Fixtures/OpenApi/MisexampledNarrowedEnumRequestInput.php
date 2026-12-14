<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldExamples;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Fixture rules source giving a narrowed enum field an example its enum lists
 * but its narrowing refuses.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class MisexampledNarrowedEnumRequestInput implements DefinesFieldExamples, DefinesInputSchema
{
    /**
     * Return the Laravel validation rules for the request.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return NarrowedEnumRequestInput::rules();
    }

    /**
     * Return the example values keyed by rules key.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function fieldExamples(): array
    {
        return ['status' => 'banned'];
    }
}
