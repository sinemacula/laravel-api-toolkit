<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Validation\Rule;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Fixture rules source subscribing to a newsletter, whose presence rules are
 * all rule objects.
 *
 * Accepting the newsletter requires an email and the name key, and declining it
 * forbids a frequency.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class SubscriptionRequestInput implements DefinesInputSchema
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
            'newsletter' => ['required', 'boolean'],
            'country'    => [Rule::requiredIf(true), 'string'],
            'email'      => [Rule::requiredIfAccepted('newsletter'), 'email'],
            'name'       => [Rule::presentIf('newsletter', true), 'nullable', 'string'],
            'frequency'  => [Rule::missingIf('newsletter', false), 'string'],
        ];
    }
}
