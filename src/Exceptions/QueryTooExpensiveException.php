<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Exceptions;

use SineMacula\ApiToolkit\Concerns\QueryParameterValidator;
use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesErrorMeta;
use SineMacula\ApiToolkit\Query\QueryCostLimits;
use SineMacula\Http\Enums\HttpStatus;

/**
 * Raised when a request exceeds a query cost cap.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class QueryTooExpensiveException extends ApiException implements DefinesErrorMeta
{
    /** @var \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface The internal error code */
    public const ErrorCodeInterface CODE = ErrorCode::QUERY_TOO_EXPENSIVE;

    /** @var \SineMacula\Http\Enums\HttpStatus The HTTP status code */
    public const HttpStatus HTTP_STATUS = HttpStatus::UNPROCESSABLE_CONTENT;

    /**
     * Create the exception for a cap the request exceeded.
     *
     * @param  string  $parameter
     * @param  string  $pointer
     * @param  string  $reason
     * @param  int  $limit
     * @param  int  $actual
     * @return self
     */
    public static function exceeded(string $parameter, string $pointer, string $reason, int $limit, int $actual): self
    {
        return new self([
            'parameter' => $parameter,
            'pointer'   => $pointer,
            'reason'    => $reason,
            'limit'     => $limit,
            'actual'    => $actual,
        ]);
    }

    /**
     * Return the schema of the meta naming the cap exceeded and where.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function metaSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'parameter' => ['type' => 'string'],
                'pointer'   => ['type' => 'string'],
                'reason'    => ['type' => 'string', 'enum' => [...QueryCostLimits::NAMES, QueryParameterValidator::MAX_LIMIT]],
                'limit'     => ['type' => 'integer'],
                'actual'    => ['type' => 'integer'],
            ],
            'required'             => ['parameter', 'pointer', 'reason', 'limit', 'actual'],
            'additionalProperties' => false,
        ];
    }
}
