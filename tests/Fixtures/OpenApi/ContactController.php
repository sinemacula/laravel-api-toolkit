<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Tests\Fixtures\Input\ContactPayload;

/**
 * Fixture controller accepting a contact whose phone is required from a later
 * API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ContactController
{
    /**
     * Create a contact.
     *
     * @param  \Tests\Fixtures\Input\ContactPayload  $input
     * @return void
     */
    public function store(ContactPayload $input): void {}
}
