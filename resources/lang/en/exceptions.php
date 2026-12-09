<?php

declare(strict_types = 1);

use SineMacula\ApiToolkit\Enums\ErrorCode;

return [

    // General errors
    ErrorCode::UNHANDLED_ERROR->getCode() => [
        'title'  => 'Unknown Error',
        'detail' => 'Oh no! Something has gone wrong!',
    ],

    // HTTP errors
    ErrorCode::BAD_REQUEST->getCode() => [
        'title'  => 'Bad Request',
        'detail' => 'There was an issue with the request, please try again',
    ],

    ErrorCode::UNAUTHENTICATED->getCode() => [
        'title'  => 'Unauthenticated',
        'detail' => 'This request requires authentication',
    ],

    ErrorCode::FORBIDDEN->getCode() => [
        'title'  => 'Forbidden',
        'detail' => 'You do not have the necessary privileges to perform this action',
    ],

    ErrorCode::NOT_FOUND->getCode() => [
        'title'  => 'Not Found',
        'detail' => 'The requested resource could not be found',
    ],

    ErrorCode::NOT_ALLOWED->getCode() => [
        'title'  => 'Method Not Allowed',
        'detail' => 'This request is not permitted',
    ],

    ErrorCode::TOKEN_MISMATCH->getCode() => [
        'title'  => 'CSRF token mismatch',
        'detail' => 'The provided CSRF token is invalid or expired, and the request cannot be processed',
    ],

    ErrorCode::INVALID_INPUT->getCode() => [
        'title'  => 'Invalid Input',
        'detail' => 'The information supplied was invalid',
    ],

    ErrorCode::TOO_MANY_REQUESTS->getCode() => [
        'title'  => 'Too Many Requests',
        'detail' => 'The resource was requested too frequently',
    ],

    ErrorCode::CONFLICT->getCode() => [
        'title'  => 'Conflict',
        'detail' => 'The request could not be completed due to a conflict with the current state of the resource',
    ],

    ErrorCode::GONE->getCode() => [
        'title'  => 'Gone',
        'detail' => 'The requested resource is no longer available',
    ],

    ErrorCode::PAYLOAD_TOO_LARGE->getCode() => [
        'title'  => 'Payload Too Large',
        'detail' => 'The request payload exceeds the maximum permitted size',
    ],

    ErrorCode::LOCKED->getCode() => [
        'title'  => 'Locked',
        'detail' => 'The requested resource is locked',
    ],

    ErrorCode::SERVICE_UNAVAILABLE->getCode() => [
        'title'  => 'Service Unavailable',
        'detail' => 'The service is temporarily unavailable, please try again a little later',
    ],

    // The catalogue name; HttpException renders its status title instead
    ErrorCode::HTTP_ERROR->getCode() => [
        'title'  => 'HTTP Error',
        'detail' => 'The request could not be completed',
    ],

    // Precondition errors
    ErrorCode::PRECONDITION_FAILED->getCode() => [
        'title'  => 'Precondition Failed',
        'detail' => 'The resource has changed since it was read, please fetch it again before retrying',
    ],

    ErrorCode::PRECONDITION_REQUIRED->getCode() => [
        'title'  => 'Precondition Required',
        'detail' => 'This request must be conditional, please send the If-Match header with the tag of the resource it changes',
    ],

    // Media type errors
    ErrorCode::UNSUPPORTED_MEDIA_TYPE->getCode() => [
        'title'  => 'Unsupported Media Type',
        'detail' => 'The request body is in a format this endpoint does not accept, please check its Content-Type',
    ],

    // Idempotency errors
    ErrorCode::IDEMPOTENCY_KEY_REQUIRED->getCode() => [
        'title'  => 'Idempotency Key Required',
        'detail' => 'This request must send an Idempotency-Key header, please send a new unique key with it',
    ],

    ErrorCode::INVALID_IDEMPOTENCY_KEY->getCode() => [
        'title'  => 'Invalid Idempotency Key',
        'detail' => 'The Idempotency-Key header must be a single value of 1 to 255 printable ASCII characters',
    ],

    ErrorCode::IDEMPOTENCY_KEY_IN_USE->getCode() => [
        'title'  => 'Idempotency Key In Use',
        'detail' => 'A request with this Idempotency-Key is still being processed, please retry it shortly',
    ],

    ErrorCode::IDEMPOTENCY_KEY_REUSED->getCode() => [
        'title'  => 'Idempotency Key Reused',
        'detail' => 'This Idempotency-Key was already used for a different request, please send a new key',
    ],

    // Application errors
    ErrorCode::MAINTENANCE_MODE->getCode() => [
        'title'  => 'Maintenance Mode',
        'detail' => (is_string($name = config('app.name')) ? $name : 'The application') . ' is currently in maintenance mode, please try again a little later',
    ],

    ErrorCode::QUERY_TOO_EXPENSIVE->getCode() => [
        'title'  => 'Query Too Expensive',
        'detail' => 'The query exceeds a limit on how much work a single request may ask for, please narrow it and try again',
    ],

    // API versioning errors
    ErrorCode::API_VERSION_REQUIRED->getCode() => [
        'title'  => 'API Version Required',
        'detail' => 'The request must name the API version it was built against',
    ],

    ErrorCode::UNSUPPORTED_API_VERSION->getCode() => [
        'title'  => 'Unsupported API Version',
        'detail' => 'The requested API version is not one this API serves',
    ],

    ErrorCode::RETIRED_API_VERSION->getCode() => [
        'title'  => 'Retired API Version',
        'detail' => 'The requested API version has been retired, please migrate to a supported version',
    ],

    // Generic HTTP error titles, keyed by status code (e.g. 404 => 'Not Found')
    // to override the status-derived default; 'unknown' covers a status with no
    // enum case
    'http' => [
        'unknown' => 'Unknown Error',
    ],

];
