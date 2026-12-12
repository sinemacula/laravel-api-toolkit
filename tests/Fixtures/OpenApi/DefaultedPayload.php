<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Validation\Rule;
use SineMacula\ApiToolkit\Services\Input\Payload;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;

/**
 * Payload whose optional fields take the defaults of their properties.
 *
 * The note defaults to null, as a partial update marks a field left unchanged,
 * and the name is always required, so its default never applies.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DefaultedPayload extends Payload
{
    /**
     * Create a new DefaultedPayload instance.
     *
     * @param  string  $name
     * @param  bool  $notify
     * @param  int  $retryLimit
     * @param  \Tests\Fixtures\Enums\Magnitude  $magnitude
     * @param  \Tests\Fixtures\Enums\Platform  $platform
     * @param  list<string>  $labels
     * @param  string|null  $note
     */
    public function __construct(

        /** The always required name */
        public readonly string $name = 'Untitled',

        /** Whether to notify, read from a boolean */
        public readonly bool $notify = true,

        /** The retry limit, read from the retry_limit body key */
        public readonly int $retryLimit = 3,

        /** The magnitude, read from its backed value */
        public readonly Magnitude $magnitude = Magnitude::ONE,

        /** The platform, read from its wire name */
        public readonly Platform $platform = Platform::MOBILE_APP,

        /** The labels */
        public readonly array $labels = [],

        /** The note, left unchanged when omitted */
        public readonly ?string $note = null,
    ) {}

    /**
     * Return the Laravel validation rules for this input.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return [
            'name'        => ['required', 'string'],
            'notify'      => ['sometimes', 'boolean'],
            'retry_limit' => ['sometimes', 'integer', 'min:1'],
            'magnitude'   => ['sometimes', Rule::enum(Magnitude::class)],
            'platform'    => ['sometimes', new PureEnum(Platform::class)],
            'labels'      => ['sometimes', 'array'],
            'labels.*'    => ['string'],
            'note'        => ['sometimes', 'nullable', 'string'],
        ];
    }
}
