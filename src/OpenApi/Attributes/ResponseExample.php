<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

use SineMacula\Http\Enums\HttpStatus;

/**
 * Declare a named example of an action's success response body, read from a
 * JSON file holding the body as sent, or an Example Object in a `.example.json`
 * file.
 *
 * The file is relative to `<docs_path>/examples/`; an audience's copy under
 * `audiences/<name>/examples/` replaces it for that audience. Only a body
 * declared as DefinesSchema shapes takes one, since every other body's examples
 * are generated.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class ResponseExample
{
    /** The message for a status outside the success range */
    private const string STATUS_MESSAGE = 'A response example must name a success status, [%d] given; declare an error example with #[ErrorExample]';

    /** The kind of example the failure messages name */
    private const string KIND = 'A response example';

    /**
     * Create a new response-example directive.
     *
     * @param  \SineMacula\Http\Enums\HttpStatus  $status
     * @param  string  $name
     * @param  string  $file
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The success status whose body the example shows. */
        public HttpStatus $status,

        /** The name the example is exported under. */
        public string $name,

        /** The path of the example's JSON file, relative to the examples directory. */
        public string $file,
    ) {
        if (!$status->isSuccess()) {
            throw new \InvalidArgumentException(sprintf(self::STATUS_MESSAGE, $status->value));
        }

        ExampleDeclaration::assertName(self::KIND, $name);
        ExampleDeclaration::assertFile(self::KIND, $file);
    }
}
