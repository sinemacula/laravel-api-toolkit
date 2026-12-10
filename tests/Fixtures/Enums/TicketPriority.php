<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture string-backed enum cast on a ticket's priority.
 *
 * Only a route key or a graded ticket's declared grade reaches its component.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum TicketPriority: string
{
    case LOW  = 'low';
    case HIGH = 'high';
}
