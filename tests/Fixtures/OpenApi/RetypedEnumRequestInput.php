<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Validation\Rule;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\UserLevel;

/**
 * Fixture rules source whose type rules accept only some of an enum's values.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RetypedEnumRequestInput implements DefinesInputSchema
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
            'level'    => ['required', 'string', Rule::enum(UserLevel::class)],
            'flag'     => ['boolean', Rule::enum(Magnitude::class)],
            'platform' => ['nullable', 'integer', new PureEnum(Platform::class)],
        ];
    }
}
