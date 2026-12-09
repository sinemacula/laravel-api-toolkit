<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Metadata;

/**
 * Immutable descriptor for a single error code's OpenAPI contract.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ErrorDescriptor
{
    /**
     * Create a new error descriptor.
     *
     * @param  int  $code
     * @param  int  $httpStatus
     * @param  string|null  $title
     * @param  string  $detail
     * @param  string|null  $source
     * @param  array<string, mixed>|null  $meta
     */
    public function __construct(

        /** The integer error code, e.g. 10103 */
        public int $code,

        /** The resolved HTTP status code, e.g. 404 */
        public int $httpStatus,

        /** The canonical title string, or null when none is defined */
        public ?string $title,

        /** The canonical detail string */
        public string $detail,

        /** The owning exception class, or null when none is known */
        public ?string $source = null,

        /** The JSON-Schema of the error meta, or null when none is declared */
        public ?array $meta = null,
    ) {}

    /**
     * Return the code's name: its title, else one derived from the code.
     *
     * @return string
     */
    public function name(): string
    {
        return $this->title ?? sprintf('Error %d', $this->code);
    }
}
