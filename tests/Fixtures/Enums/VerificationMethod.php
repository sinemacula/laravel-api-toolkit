<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

use SineMacula\ApiToolkit\OpenApi\Attributes\Description;

/**
 * Fixture string-backed enum describing itself and one of its cases.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Description('How a user proves they own an account.')]
enum VerificationMethod: string
{
    #[Description('A one-time code sent by **text message**.')]
    case SMS = 'sms';

    case EMAIL = 'email';
}
