<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;

/**
 * An example read from a declared example file: its value, with the summary and
 * description an Example Object file gives it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DeclaredExample
{
    /** The keys an Example Object file may hold */
    private const array KEYS = ['summary', 'description', 'value'];

    /** The message for a file that is not an object with a summary and a value */
    private const string SHAPE_MESSAGE = 'The example file [%s] must hold an Example Object: a JSON object with a summary and a value.';

    /** The message for a file holding a key an Example Object does not take */
    private const string UNKNOWN_KEY_MESSAGE = 'The example file [%s] holds the unknown key [%s]; an Example Object takes only summary, description and value.';

    /** The message for a summary or description that is not a string */
    private const string STRING_MESSAGE = 'The example file [%s] must give its %s as a string.';

    /**
     * Constructor.
     *
     * @param  mixed  $value
     * @param  string|null  $summary
     * @param  string|null  $description
     */
    public function __construct(

        /** The example's value, decoded with JSON objects as objects. */
        public mixed $value,

        /** The short summary of the example, if any. */
        public ?string $summary = null,

        /** The long description of the example, if any. */
        public ?string $description = null,
    ) {}

    /**
     * Read the decoded contents of an Example Object file.
     *
     * @param  mixed  $decoded
     * @param  string  $path
     * @return self
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public static function fromExampleObject(mixed $decoded, string $path): self
    {
        if (!$decoded instanceof \stdClass || !property_exists($decoded, 'summary') || !property_exists($decoded, 'value')) {
            throw new ExampleDeclarationException(sprintf(self::SHAPE_MESSAGE, $path));
        }

        $fields  = get_object_vars($decoded);
        $unknown = array_diff(array_keys($fields), self::KEYS);

        if ($unknown !== []) {
            throw new ExampleDeclarationException(sprintf(self::UNKNOWN_KEY_MESSAGE, $path, reset($unknown)));
        }

        return new self($decoded->value, self::text($fields, 'summary', $path), self::text($fields, 'description', $path));
    }

    /**
     * Build the Example Object, its summary and description given only when
     * set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $text = array_filter(['summary' => $this->summary, 'description' => $this->description], static fn (?string $text): bool => $text !== null);

        return $text + ['value' => $this->value];
    }

    /**
     * Read a text field of an Example Object file, null when it is absent.
     *
     * @param  array<array-key, mixed>  $fields
     * @param  string  $key
     * @param  string  $path
     * @return string|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private static function text(array $fields, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $fields)) {
            return null;
        }

        if (!is_string($fields[$key])) {
            throw new ExampleDeclarationException(sprintf(self::STRING_MESSAGE, $path, $key));
        }

        return $fields[$key];
    }
}
