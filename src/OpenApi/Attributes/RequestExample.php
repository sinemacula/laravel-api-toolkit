<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Declare a named example of an action's request body, or on a webhook's class
 * of the webhook's, read from a JSON file holding the body as sent, or an
 * Example Object in a `.example.json` file.
 *
 * The file is relative to `<docs_path>/examples/`; an audience's copy under
 * `audiences/<name>/examples/` replaces it for that audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class RequestExample
{
    /** The kind of example the failure messages name */
    private const string KIND = 'A request example';

    /**
     * Create a new request-example directive.
     *
     * @param  string  $name
     * @param  string  $file
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The name the example is exported under. */
        public string $name,

        /** The path of the example's JSON file, relative to the examples directory. */
        public string $file,
    ) {
        ExampleDeclaration::assertName(self::KIND, $name);
        ExampleDeclaration::assertFile(self::KIND, $file);
    }
}
