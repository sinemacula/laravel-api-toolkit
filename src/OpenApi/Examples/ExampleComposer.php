<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException;

/**
 * Validates the examples an assembled document carries, then generates one for
 * every JSON request body, success body and path parameter that has none, and
 * one for each named resource schema.
 *
 * A body, path parameter or resource schema needing an undocumented value gets
 * no example and is reported; the envelope of a wholly undocumented body gets
 * none silently.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ExampleComposer
{
    /** The message reporting a target skipped for an undocumented value */
    private const string SKIPPED_MESSAGE = 'No example for %s in the [%s] audience: the value at #%s is undocumented.';

    /** The message for a target no generated value satisfies */
    private const string UNSATISFIED_MESSAGE = 'The exporter could not generate an example for %s in the [%s] audience: none of its values satisfies the schema at #%s. %s';

    /** The remedy for a request value the generator finds none for */
    private const string REQUEST_REMEDY = 'Give the field a value with fieldExamples() on its rules source.';

    /** The remedy for a response value the generator finds none for */
    private const string RESPONSE_REMEDY = 'Give the field a value with ->openapi()->example(), or an examples keyword in its DefinesSchema.';

    /** The remedy for a path parameter value the generator finds none for */
    private const string PATH_PARAMETER_REMEDY = 'Declare one with #[PathParameterExample] on the action.';

    /** The message for a target whose schema admits no value at all */
    private const string EMPTY_MESSAGE = 'The exporter could not generate an example for %s in the [%s] audience: the schema at #%s admits no value.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleValidator  $validator
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder  $envelopes
     */
    public function __construct(

        /** The validator of the examples the document already carries. */
        private ExampleValidator $validator = new ExampleValidator,

        /** The builder of the envelope wrapping an undocumented body. */
        private EnvelopeBuilder $envelopes = new EnvelopeBuilder,
    ) {}

    /**
     * Compose the examples of an assembled document for its audience, giving
     * each named resource schema the value its responses hold, and each page
     * shape of a response a page of its operation's records, its cursors on the
     * column given for the operation, else on id.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $audience
     * @param  list<array-key>  $resources
     * @param  array<string, array<string, string>>  $cursorColumns
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposition
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException
     */
    public function compose(array $document, string $audience, array $resources = [], array $cursorColumns = []): ExampleComposition
    {
        $schemas   = SchemaDocument::of($document);
        $generator = new ExampleGenerator($schemas);
        $pager     = new ExamplePager($schemas, $generator, $cursorColumns);
        $skipped   = [];
        $opaque    = $this->envelopes->undocumentedEnvelope();

        $this->validator->validate($document, $schemas, $audience);

        foreach (Body::in((array) $schemas->node('')) as $body) {

            if ($body->scope === null || $schemas->node($body->schemaPointer()) === $opaque) {
                continue;
            }

            $examples = $generator->generate($body->schemaPointer(), $body->scope);

            if ($examples instanceof MissingValue) {
                $skipped[] = $this->skip($body->target, self::remedy($body->scope), $examples, $audience);

                continue;
            }

            $examples = $pager->page($body, $examples);

            $this->assertMatches($schemas, $body->schemaPointer(), $body->target, array_map(static fn (array $example): mixed => $example['value'], $examples), $audience);

            $document['paths'] = $this->withValue((array) $document['paths'], array_slice($body->keys, 1), 'examples', $examples);
        }

        $document = $this->withPathParameterExamples($document, $schemas, $generator, $audience, $skipped);

        foreach ($resources as $name) {

            $pointer = SchemaDocument::append('/components/schemas', $name);
            $example = $generator->example($pointer, ExampleScope::RESPONSE);

            if ($example instanceof MissingValue) {
                $skipped[] = $this->skip('#' . $pointer, self::RESPONSE_REMEDY, $example, $audience);

                continue;
            }

            $this->assertMatches($schemas, $pointer, '#' . $pointer, [$example], $audience);

            $document['components'] = $this->withValue((array) $document['components'], ['schemas', $name], 'examples', [$example]);
        }

        return new ExampleComposition($document, $skipped);
    }

    /**
     * Give every path parameter without an example the value a request sends,
     * reporting each one skipped for an undocumented value.
     *
     * @param  array<string, mixed>  $document
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator  $generator
     * @param  string  $audience
     * @param  list<string>  $skipped
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException
     */
    private function withPathParameterExamples(array $document, SchemaDocument $schemas, ExampleGenerator $generator, string $audience, array &$skipped): array
    {
        foreach (Parameter::in($document) as $parameter) {

            if ($parameter->parameter['in'] !== 'path' || array_key_exists('example', $parameter->parameter) || array_key_exists('examples', $parameter->parameter)) {
                continue;
            }

            $example = $generator->example($parameter->schemaPointer(), ExampleScope::REQUEST);

            if ($example instanceof MissingValue && self::admitsNothing($schemas->node($example->pointer))) {
                throw new ExampleGenerationException(sprintf(self::EMPTY_MESSAGE, $parameter->target, $audience, $example->pointer));
            }

            if ($example instanceof MissingValue) {
                $skipped[] = $this->skip($parameter->target, self::PATH_PARAMETER_REMEDY, $example, $audience);

                continue;
            }

            $this->assertMatches($schemas, $parameter->schemaPointer(), $parameter->target, [$example], $audience);

            $document = $this->withValue($document, $parameter->keys, 'example', $example);
        }

        return $document;
    }

    /**
     * Determine whether a schema admits no value, listing an empty enum.
     *
     * @param  mixed  $schema
     * @return bool
     */
    private static function admitsNothing(mixed $schema): bool
    {
        return is_array($schema) && ($schema['enum'] ?? null) === [];
    }

    /**
     * Name the remedy for a value of a body of the scope the generator finds
     * none for.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope  $scope
     * @return string
     */
    private static function remedy(ExampleScope $scope): string
    {
        return $scope === ExampleScope::REQUEST ? self::REQUEST_REMEDY : self::RESPONSE_REMEDY;
    }

    /**
     * Report a target left without an example for an undocumented value,
     * failing with the remedy when the value is not undocumented.
     *
     * @param  string  $target
     * @param  string  $remedy
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\MissingValue  $missing
     * @param  string  $audience
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException
     */
    private function skip(string $target, string $remedy, MissingValue $missing, string $audience): string
    {
        if (!$missing->undocumented) {
            throw new ExampleGenerationException(sprintf(self::UNSATISFIED_MESSAGE, $target, $audience, $missing->pointer, $remedy));
        }

        return sprintf(self::SKIPPED_MESSAGE, $target, $audience, $missing->pointer);
    }

    /**
     * Assert that every generated example matches the schema at a pointer.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  string  $pointer
     * @param  string  $target
     * @param  array<array-key, mixed>  $examples
     * @param  string  $audience
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException
     */
    private function assertMatches(SchemaDocument $schemas, string $pointer, string $target, array $examples, string $audience): void
    {
        foreach ($examples as $name => $value) {

            $mismatch = $schemas->mismatch($value, $pointer);

            if ($mismatch !== null) {
                throw new ExampleMismatchException(sprintf(ExampleValidator::MISMATCH_MESSAGE, 'generated', $name, $target, $audience, $mismatch));
            }
        }
    }

    /**
     * Write a value under a key of the object the keys lead to from a node.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<int|string>  $keys
     * @param  string  $key
     * @param  mixed  $value
     * @return array<array-key, mixed>
     */
    private function withValue(array $node, array $keys, string $key, mixed $value): array
    {
        if ($keys === []) {
            return [...$node, $key => $value];
        }

        $next = array_shift($keys);

        $node[$next] = $this->withValue((array) $node[$next], $keys, $key, $value);

        return $node;
    }
}
