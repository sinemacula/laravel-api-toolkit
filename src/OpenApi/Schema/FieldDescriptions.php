<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldDescriptions;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;

/**
 * Writes the descriptions a rules source gives its fields onto the schema
 * translated from its rules.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class FieldDescriptions
{
    /** The message for a description whose key names no field */
    private const string UNKNOWN_MESSAGE = 'The field description [%s] on %s names no field its rules declare.';

    /** The message for a description whose key names a prohibited field */
    private const string PROHIBITED_MESSAGE = 'The field description [%s] on %s names a field its rules prohibit.';

    /** The message for a description that is not a non-blank string */
    private const string BLANK_MESSAGE = 'The field description [%s] on %s must be a non-blank string.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldLocator  $locator
     */
    public function __construct(

        /** The finder of the node each rules key names. */
        private FieldLocator $locator = new FieldLocator,
    ) {}

    /**
     * Write each description the source gives onto the node its rules key
     * names.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  string  $source
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     */
    public function apply(array $schema, string $source): array
    {
        if (!is_subclass_of($source, DefinesFieldDescriptions::class)) {
            return $schema;
        }

        foreach ($source::fieldDescriptions() as $key => $description) {

            $path = $this->locator->locate($schema, (string) $key)
                ?? throw new FieldDocumentationException(sprintf(self::UNKNOWN_MESSAGE, $key, $source));

            if ($this->locator->read($schema, $path) === false) {
                throw new FieldDocumentationException(sprintf(self::PROHIBITED_MESSAGE, $key, $source));
            }

            if (!is_string($description) || trim($description) === '') {
                throw new FieldDocumentationException(sprintf(self::BLANK_MESSAGE, $key, $source));
            }

            $schema = $this->locator->update($schema, $path, static fn (array $node): array => [...$node, 'description' => $description]);
        }

        return $schema;
    }
}
