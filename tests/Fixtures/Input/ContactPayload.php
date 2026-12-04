<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Input;

use SineMacula\ApiToolkit\Services\Input\Payload;
use SineMacula\ApiToolkit\Versioning\Rules\RequiredFromVersion;

/**
 * Payload fixture whose phone is required from an API version on, defaulting
 * for the older versions that may leave it out.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ContactPayload extends Payload
{
    /**
     * Create a new ContactPayload instance.
     *
     * @param  string  $name
     * @param  string|null  $phone
     */
    public function __construct(

        /** The contact's name */
        public readonly string $name,

        /** The contact's phone, absent from older versions */
        public readonly ?string $phone = null,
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
            'name'  => ['required', 'string'],
            'phone' => [new RequiredFromVersion('2027-01-01'), 'string'],
        ];
    }
}
