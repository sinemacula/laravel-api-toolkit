<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\Http\Enums\HttpStatus;

/**
 * Declare an action's own example of an error it answers with, read from a JSON
 * file holding the body as sent, or an Example Object in a `.example.json`
 * file.
 *
 * It replaces the code's shared example on the action's response for the
 * status. The file is relative to `<docs_path>/examples/`; an audience's copy
 * under `audiences/<name>/examples/` replaces it for that audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class ErrorExample
{
    /** The message for a status outside the error range */
    private const string STATUS_MESSAGE = 'An error example must name an error status, [%d] given';

    /** The kind of example the failure messages name */
    private const string KIND = 'An error example';

    /**
     * Create a new error-example directive.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @param  \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface  $code
     * @param  string  $file
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The error status whose body the example shows. */
        public HttpStatus $status,

        /** The error code the example carries. */
        public ErrorCodeInterface $code,

        /** The path of the example's JSON file, relative to the examples directory. */
        public string $file,
    ) {
        if (!$status->isClientError() && !$status->isServerError()) {
            throw new \InvalidArgumentException(sprintf(self::STATUS_MESSAGE, $status->value));
        }

        ExampleDeclaration::assertFile(self::KIND, $file);
    }
}
