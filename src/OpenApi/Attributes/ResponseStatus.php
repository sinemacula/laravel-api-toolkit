<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

use SineMacula\Http\Enums\HttpStatus;

/**
 * Declare the success status of an action, overriding the derived one.
 *
 * A no-content status (204 or 205) has no body, so it cannot sit beside a
 * #[ResponseSchema]. A description replaces the generated one, so the derived
 * status may be declared just to describe its response.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ResponseStatus
{
    /** The success statuses whose response carries no body */
    private const array NO_CONTENT_STATUSES = [HttpStatus::NO_CONTENT, HttpStatus::RESET_CONTENT];

    /**
     * Create a new response-status directive.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @param  string|null  $description
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The success status the action answers with. */
        public HttpStatus $status,

        /** The description of the success response, replacing the generated one. */
        public ?string $description = null,
    ) {
        if (!$status->isSuccess()) {
            throw new \InvalidArgumentException(sprintf('A response status must be a success status, [%d] given', $status->value));
        }

        if ($description !== null && trim($description) === '') {
            throw new \InvalidArgumentException('A response description must not be blank');
        }
    }

    /**
     * Determine whether the declared status answers with no body.
     *
     * @return bool
     */
    public function hasNoContent(): bool
    {
        return in_array($this->status, self::NO_CONTENT_STATUSES, true);
    }
}
