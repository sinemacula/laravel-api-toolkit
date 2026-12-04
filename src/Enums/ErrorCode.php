<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Enums;

use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\Concerns\ProvidesCode;

/**
 * Error code enumeration.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum ErrorCode: int implements ErrorCodeInterface
{
    use ProvidesCode;

    // Server errors
    case UNHANDLED_ERROR = 10001;

    // HTTP errors
    case BAD_REQUEST         = 10100;
    case UNAUTHENTICATED     = 10101;
    case FORBIDDEN           = 10102;
    case NOT_FOUND           = 10103;
    case NOT_ALLOWED         = 10104;
    case TOKEN_MISMATCH      = 10105;
    case INVALID_INPUT       = 10106;
    case TOO_MANY_REQUESTS   = 10107;
    case CONFLICT            = 10108;
    case GONE                = 10109;
    case PAYLOAD_TOO_LARGE   = 10110;
    case LOCKED              = 10111;
    case SERVICE_UNAVAILABLE = 10112;
    case HTTP_ERROR          = 10113;

    // Precondition errors
    case PRECONDITION_FAILED   = 10114;
    case PRECONDITION_REQUIRED = 10115;

    // Media type errors
    case UNSUPPORTED_MEDIA_TYPE = 10116;

    // Idempotency errors
    case IDEMPOTENCY_KEY_REQUIRED = 10117;
    case INVALID_IDEMPOTENCY_KEY  = 10118;
    case IDEMPOTENCY_KEY_IN_USE   = 10119;
    case IDEMPOTENCY_KEY_REUSED   = 10120;

    // API errors
    case MAINTENANCE_MODE    = 10200;
    case QUERY_TOO_EXPENSIVE = 10201;

    // API versioning errors
    case API_VERSION_REQUIRED    = 10202;
    case UNSUPPORTED_API_VERSION = 10203;
    case RETIRED_API_VERSION     = 10204;
}
