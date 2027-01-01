<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Input whose array fields require keys.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RequiredKeysRequestInput implements DefinesInputSchema
{
    /**
     * Return the Laravel validation rules for the input.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return [
            'labels'         => 'required|array|required_array_keys:en',
            'labels.*'       => 'string',
            'address'        => ['sometimes', 'nullable', 'array:line_1,line_2,city', 'required_array_keys:line_1,city'],
            'address.line_1' => ['required_with:address', 'string'],
            'address.line_2' => ['nullable', 'string'],
            'address.city'   => ['required_with:address', 'string'],
        ];
    }
}
