<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldExamples;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;

/**
 * Writes the example values a rules source gives its fields onto the schema
 * translated from its rules.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class FieldExamples
{
    /** The message for an example whose key names no field */
    private const string UNKNOWN_MESSAGE = 'The field example [%s] on %s names no field its rules declare.';

    /** The message for an example whose key names a prohibited field */
    private const string PROHIBITED_MESSAGE = 'The field example [%s] on %s names a field its rules prohibit.';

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
     * Write each example the source gives onto the node its rules key names.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  string  $source
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function apply(array $schema, string $source): array
    {
        if (!is_subclass_of($source, DefinesFieldExamples::class)) {
            return $schema;
        }

        foreach ($source::fieldExamples() as $key => $value) {

            $path = $this->locator->locate($schema, (string) $key)
                ?? throw new ExampleDeclarationException(sprintf(self::UNKNOWN_MESSAGE, $key, $source));

            if ($this->locator->read($schema, $path) === false) {
                throw new ExampleDeclarationException(sprintf(self::PROHIBITED_MESSAGE, $key, $source));
            }

            $schema = $this->locator->update($schema, $path, static fn (array $node): array => [...$node, 'examples' => [$value]]);
        }

        return $schema;
    }
}
