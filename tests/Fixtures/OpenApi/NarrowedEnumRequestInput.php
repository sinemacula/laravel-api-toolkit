<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Validation\Rule;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Enums\UserStatus;

/**
 * Fixture rules source whose enum fields each accept only some cases.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class NarrowedEnumRequestInput implements DefinesInputSchema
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
            'status'   => ['required', Rule::enum(UserStatus::class)->only([UserStatus::ACTIVE, UserStatus::INACTIVE])],
            'platform' => ['nullable', (new PureEnum(Platform::class))->except(Platform::WEB)],
        ];
    }
}
