<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture pure enum whose case names collide once put in snake case.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum CollidingAccountEvent
{
    // phpcs:disable SineMacula.NamingConventions.ValidEnumCaseName.NotUpperSnakeCase
    case PasswordReset;

    // phpcs:enable SineMacula.NamingConventions.ValidEnumCaseName.NotUpperSnakeCase
    case PASSWORD_RESET;
}
