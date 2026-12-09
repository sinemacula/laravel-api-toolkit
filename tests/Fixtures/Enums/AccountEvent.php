<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

/**
 * Fixture pure enum whose case names are not in upper snake case.
 *
 * Proves a case name is put in snake case on the wire, keeping a run of
 * capitals as one word.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum AccountEvent
{
    // phpcs:disable SineMacula.NamingConventions.ValidEnumCaseName.NotUpperSnakeCase
    case PasswordReset;
    case HTTPError;
    case Tls13Handshake;
    case emailChanged;
    // phpcs:enable SineMacula.NamingConventions.ValidEnumCaseName.NotUpperSnakeCase
}
