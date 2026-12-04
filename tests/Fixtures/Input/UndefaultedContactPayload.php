<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Input;

use SineMacula\ApiToolkit\Services\Input\Payload;
use SineMacula\ApiToolkit\Versioning\Rules\RequiredFromVersion;

/**
 * Payload fixture whose phone is required from an API version on, but which
 * gives the property no default for the older versions.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class UndefaultedContactPayload extends Payload
{
    /**
     * Create a new UndefaultedContactPayload instance.
     *
     * @param  string|null  $phone
     */
    public function __construct(

        /** The contact's phone, nullable but without a default */
        public readonly ?string $phone,
    ) {}

    /**
     * Return the Laravel validation rules for this input.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return ['phone' => ['string', new RequiredFromVersion('2027-01-01')]];
    }
}
