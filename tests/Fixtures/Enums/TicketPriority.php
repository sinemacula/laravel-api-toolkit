<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture string-backed enum cast on the ticket columns a route can key on.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum TicketPriority: string
{
    case LOW  = 'low';
    case HIGH = 'high';
}
