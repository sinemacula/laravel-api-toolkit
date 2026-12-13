<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Exceptions;

use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseHeader;
use SineMacula\Http\Enums\HttpStatus;

/**
 * Maintenance mode exception.
 *
 * Carries the retry and refresh intervals the application was put into
 * maintenance with, when either was given.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[ResponseHeader('Retry-After', 'The number of seconds to wait, or the HTTP date after which to retry.', [
    'anyOf' => [
        ['type' => 'integer', 'minimum' => 0],
        ['type' => 'string', 'pattern' => self::HTTP_DATE_PATTERN],
    ],
])]
#[ResponseHeader('Refresh', 'The number of seconds after which the client may reload.', ['type' => 'integer'])]
final class MaintenanceModeException extends ApiException
{
    /** @var \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface The internal error code */
    public const ErrorCodeInterface CODE = ErrorCode::MAINTENANCE_MODE;

    /** @var \SineMacula\Http\Enums\HttpStatus The HTTP status code */
    public const HttpStatus HTTP_STATUS = HttpStatus::SERVICE_UNAVAILABLE;

    /** @var string An IMF-fixdate HTTP date, the form a datetime retry is sent in */
    private const string HTTP_DATE_PATTERN = '^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} '
        . '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$';
}
