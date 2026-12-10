<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesErrorMeta;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;

/**
 * Builds the components.examples set and the references to it, one example per
 * error code.
 *
 * Each example carries its code's catalogue text, so exceptions sharing a code
 * share one example.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ErrorExampleBuilder
{
    /** The component name of each per-code error example and envelope schema */
    public const string NAME_FORMAT = 'Error%d';

    /** The path prefix under which example components are referenced */
    private const string REFERENCE_PREFIX = '#/components/examples/';

    /** The path prefix under which schema components are referenced */
    private const string SCHEMA_PREFIX = '#/components/schemas/';

    /** The message for a code the error catalogue does not hold */
    private const string UNCATALOGUED_MESSAGE = 'The error code %d of [%s] is not in the error catalogue; add its namespace to api-toolkit.openapi.exception_namespaces.';

    /** The message for an exception the handler cannot render for want of a code */
    private const string CODELESS_MESSAGE = '[%s] declares no error code, so the handler cannot render it; give it a CODE constant.';

    /** The message for a status the error catalogue documents otherwise */
    private const string STATUS_MESSAGE = '[%1$s] answers %2$d with error code %3$d, which the error catalogue documents for [%4$s] as %5$d; give [%1$s] its own error code.';

    /** The message for a meta the error catalogue documents otherwise */
    private const string META_MESSAGE = '[%1$s] declares a different meta for error code %2$d than [%3$s] does; give [%1$s] its own error code.';

    /** @var array<int, \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor>|null The catalogue indexed by code, once read. */
    private ?array $descriptors = null;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     */
    public function __construct(

        /** The metadata catalogue providing the error catalogue. */
        private readonly MetadataCatalogue $catalogue,
    ) {}

    /**
     * Build the media-type examples entry referencing the exception's example.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>  $exceptionClass
     * @return array<string, array{'$ref': string}>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    public function reference(string $exceptionClass): array
    {
        $name = sprintf(self::NAME_FORMAT, $this->descriptorFor($exceptionClass)->code);

        return [$name => ['$ref' => self::REFERENCE_PREFIX . $name]];
    }

    /**
     * Resolve the catalogue entry of the exception's code, failing when the
     * catalogue documents the exception otherwise.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>  $exceptionClass
     * @return \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    public function descriptorFor(string $exceptionClass): ErrorDescriptor
    {
        if (!defined($exceptionClass . '::CODE')) {
            throw new ErrorCatalogueMismatchException(sprintf(self::CODELESS_MESSAGE, $exceptionClass));
        }

        $code       = $exceptionClass::getInternalErrorCode();
        $status     = $exceptionClass::getHttpStatusCode();
        $descriptor = $this->descriptors()[$code]
            ?? throw new ErrorCatalogueMismatchException(sprintf(self::UNCATALOGUED_MESSAGE, $code, $exceptionClass));

        if ($descriptor->httpStatus !== $status) {
            throw new ErrorCatalogueMismatchException(sprintf(self::STATUS_MESSAGE, $exceptionClass, $status, $code, $descriptor->source, $descriptor->httpStatus));
        }

        $meta = is_a($exceptionClass, DefinesErrorMeta::class, true) ? $exceptionClass::metaSchema() : null;

        if ($meta !== $descriptor->meta) {
            throw new ErrorCatalogueMismatchException(sprintf(self::META_MESSAGE, $exceptionClass, $code, $descriptor->source));
        }

        return $descriptor;
    }

    /**
     * Build the components.examples map the paths reference, ordered by code.
     *
     * @param  array<string, array<string, mixed>>  $paths
     * @return array<string, array{summary: string, value: array{error: array<string, mixed>}}>
     */
    public function build(array $paths): array
    {
        return array_map(fn (ErrorDescriptor $descriptor): array => $this->example($descriptor), $this->named($this->exampleNames($paths)));
    }

    /**
     * Resolve the descriptor of each code whose envelope schema the paths
     * reference, keyed by its component name and ordered by code.
     *
     * An operation declaring its own example of a code still references the
     * code's envelope, so the envelope outlives the shared example.
     *
     * @param  array<string, array<string, mixed>>  $paths
     * @return array<string, \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor>
     */
    public function referenced(array $paths): array
    {
        return $this->named($this->schemaNames($paths));
    }

    /**
     * Summarise a catalogued code's example by its title, else its detail.
     *
     * @param  int  $code
     * @return string
     */
    public function summary(int $code): string
    {
        $descriptor = $this->descriptors()[$code];

        return $descriptor->title ?? $descriptor->detail;
    }

    /**
     * Resolve the descriptor of each code whose component is among the names,
     * keyed by that name and ordered by code.
     *
     * @param  list<string|null>  $names
     * @return array<string, \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor>
     */
    private function named(array $names): array
    {
        $descriptors = [];

        foreach ($this->descriptors() as $code => $descriptor) {

            $name = sprintf(self::NAME_FORMAT, $code);

            if (!in_array($name, $names, true)) {
                continue;
            }

            $descriptors[$name] = $descriptor;
        }

        return $descriptors;
    }

    /**
     * Build the example object for an error code from its descriptor, its meta
     * the first example the code's meta schema gives.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor  $descriptor
     * @return array{summary: string, value: array{error: array<string, mixed>}}
     */
    private function example(ErrorDescriptor $descriptor): array
    {
        return [
            'summary' => $this->summary($descriptor->code),
            'value'   => [
                'error' => array_filter([
                    'status' => $descriptor->httpStatus,
                    'code'   => $descriptor->code,
                    // A generic HTTP error is titled by its runtime status
                    'title'  => $descriptor->code === ErrorCode::HTTP_ERROR->getCode() ? null : $descriptor->title,
                    'detail' => $descriptor->detail,
                    'meta'   => $this->arrayAt($descriptor->meta, 'examples')[0] ?? null,
                ], static fn (mixed $value): bool => $value !== null),
            ],
        ];
    }

    /**
     * List the example component names the paths' media types reference.
     *
     * @param  array<string, array<string, mixed>>  $paths
     * @return list<string|null>
     */
    private function exampleNames(array $paths): array
    {
        $names = [];

        foreach ($this->mediaTypes($paths) as $media) {
            foreach ($this->arrayAt($media, 'examples') as $example) {
                $names[] = $this->referencedName($example, self::REFERENCE_PREFIX);
            }
        }

        return $names;
    }

    /**
     * List the schema component names the paths' media types reference, alone
     * or as an option of a oneOf.
     *
     * @param  array<string, array<string, mixed>>  $paths
     * @return list<string|null>
     */
    private function schemaNames(array $paths): array
    {
        $names = [];

        foreach ($this->mediaTypes($paths) as $media) {

            $schema = $this->arrayAt($media, 'schema');

            foreach ([$schema, ...$this->arrayAt($schema, 'oneOf')] as $option) {
                $names[] = $this->referencedName($option, self::SCHEMA_PREFIX);
            }
        }

        return $names;
    }

    /**
     * Read the component name a node references under the prefix, null when it
     * references none there.
     *
     * @param  mixed  $node
     * @param  string  $prefix
     * @return string|null
     */
    private function referencedName(mixed $node, string $prefix): ?string
    {
        $reference = is_array($node) ? $node['$ref'] ?? null : null;

        return is_string($reference) && str_starts_with($reference, $prefix) ? substr($reference, strlen($prefix)) : null;
    }

    /**
     * Yield every response media type object across the paths' operations.
     *
     * @param  array<string, array<string, mixed>>  $paths
     * @return iterable<mixed>
     */
    private function mediaTypes(array $paths): iterable
    {
        foreach ($paths as $operations) {
            foreach ($operations as $operation) {
                foreach ($this->arrayAt($operation, 'responses') as $response) {
                    yield from $this->arrayAt($response, 'content');
                }
            }
        }
    }

    /**
     * Read the array held under a key of a node, empty when either is not one.
     *
     * @param  mixed  $node
     * @param  string  $key
     * @return array<array-key, mixed>
     */
    private function arrayAt(mixed $node, string $key): array
    {
        return is_array($node) && is_array($node[$key] ?? null) ? $node[$key] : [];
    }

    /**
     * Index the error catalogue by code on first use.
     *
     * @return array<int, \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor>
     */
    private function descriptors(): array
    {
        if ($this->descriptors === null) {

            $this->descriptors = [];

            foreach ($this->catalogue->getErrorCatalogue() as $descriptor) {
                $this->descriptors[$descriptor->code] = $descriptor;
            }

            ksort($this->descriptors);
        }

        return $this->descriptors;
    }
}
