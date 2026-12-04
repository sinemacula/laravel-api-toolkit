<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Exceptions;

use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\ErrorCode;

/**
 * Token mismatch exception.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class TokenMismatchException extends ApiException
{
    /** @var \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface The internal error code */
    public const ErrorCodeInterface CODE = ErrorCode::TOKEN_MISMATCH;

    /**
     * Get HTTP status code.
     *
     * 419 has no HttpStatus case, so it is returned directly.
     *
     * @return int
     */
    #[\Override]
    public static function getHttpStatusCode(): int
    {
        return 419;
    }
}
