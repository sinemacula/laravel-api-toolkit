<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Exceptions;

use Illuminate\Validation\ValidationException;
use SineMacula\ApiToolkit\Validation\Rejection;

/**
 * Raised when a version change refuses to upgrade a request, naming the input
 * it refused in the terms of the version the client requested.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class UpgradeRejectedException extends ValidationException
{
    /**
     * Create the rejection of a key renamed onto one the request also sends.
     *
     * @param  string  $path
     * @param  string  $key
     * @param  string  $renamed
     * @return self
     */
    public static function collision(string $path, string $key, string $renamed): self
    {
        return self::withMessages([$path => Rejection::message('versioning.rename_collision', ['key' => $key, 'other' => $renamed])]);
    }
}
