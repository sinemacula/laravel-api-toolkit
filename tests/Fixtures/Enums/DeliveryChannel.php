<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

use SineMacula\ApiToolkit\OpenApi\Attributes\Description;
use SineMacula\ApiToolkit\OpenApi\Attributes\Title;

/**
 * Fixture pure enum declaring its title and describing one case.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[Title('Channel of delivery')]
enum DeliveryChannel
{
    #[Description('Pushed to the mobile app.')]
    case PUSH_NOTIFICATION;

    case EMAIL;
}
