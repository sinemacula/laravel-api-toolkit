<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Docs;

use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;
use SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver;

/**
 * Builds the x-error-codes extension of a document.
 *
 * Lists each code an error response's envelope schema references and, when the
 * document has paths, each code a request can get before it reaches an
 * operation, ordered by code. A code's group is the tag group its enum is
 * mapped to, provided the document's x-tagGroups lists it; an ungrouped code
 * has none.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ErrorCodeList
{
    /** The reference to a per-code error-envelope schema */
    private const string ENVELOPE_REFERENCE = '/^#\/components\/schemas\/Error(\d+)$/';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder  $errorExamples
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver  $globalErrors
     */
    public function __construct(

        /** The metadata catalogue providing the error catalogue. */
        private MetadataCatalogue $catalogue,

        /** The checker of an exception against the error catalogue. */
        private ErrorExampleBuilder $errorExamples,

        /** The resolver of the errors a request can get before any operation. */
        private GlobalErrorResolver $globalErrors,
    ) {}

    /**
     * Build the entry of every code the document's error responses carry, and
     * of every code a request can get before it reaches an operation, ordered
     * by code.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<array{code: int, name: string, description: string, status: int, group?: string}>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    public function for(array $document): array
    {
        $paths   = $document['paths'] ?? null;
        $codes   = [...$this->documentedCodes($paths), ...$this->globalCodes($paths)];
        $groups  = $this->groups($document['x-tagGroups'] ?? null);
        $entries = [];

        foreach ($this->catalogue->getErrorCatalogue() as $descriptor) {

            if (!in_array($descriptor->code, $codes, true)) {
                continue;
            }

            $enum  = self::enumOf($descriptor);
            $entry = [
                'code'        => $descriptor->code,
                'name'        => $descriptor->name(),
                'description' => $descriptor->detail,
                'status'      => $descriptor->httpStatus,
            ];

            if (isset($groups[$enum])) {
                $entry['group'] = $groups[$enum];
            }

            $entries[$descriptor->code] = $entry;
        }

        ksort($entries);

        return array_values($entries);
    }

    /**
     * Collect the codes whose envelope schema an error response references,
     * directly or as one of a oneOf.
     *
     * @param  mixed  $paths
     * @return list<int>
     */
    private function documentedCodes(mixed $paths): array
    {
        $codes = [];

        foreach ($this->errorSchemas($paths) as $schema) {
            foreach ([$schema, ...self::arrayAt($schema, 'oneOf')] as $option) {

                $reference = is_array($option) ? $option['$ref'] ?? null : null;

                if (!is_string($reference) || preg_match(self::ENVELOPE_REFERENCE, $reference, $match) !== 1) {
                    continue;
                }

                $codes[] = (int) $match[1];
            }
        }

        return $codes;
    }

    /**
     * Collect the codes a request can get before it reaches an operation, none
     * when the document has no paths.
     *
     * @param  mixed  $paths
     * @return list<int>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    private function globalCodes(mixed $paths): array
    {
        if (!is_array($paths) || $paths === []) {
            return [];
        }

        return array_map(fn (string $exception): int => $this->errorExamples->descriptorFor($exception)->code, $this->globalErrors->exceptions());
    }

    /**
     * Yield the body schema of every non-2xx response across the paths'
     * operations.
     *
     * @param  mixed  $paths
     * @return iterable<array<array-key, mixed>>
     */
    private function errorSchemas(mixed $paths): iterable
    {
        foreach ($this->operations($paths) as $operation) {

            $errors = array_filter(self::arrayAt($operation, 'responses'), static fn (int|string $status): bool => !str_starts_with((string) $status, '2'), ARRAY_FILTER_USE_KEY);

            foreach ($errors as $response) {
                foreach (self::arrayAt($response, 'content') as $media) {
                    yield self::arrayAt($media, 'schema');
                }
            }
        }
    }

    /**
     * Yield every entry of the paths' path items, their operations among them.
     *
     * @param  mixed  $paths
     * @return iterable<mixed>
     */
    private function operations(mixed $paths): iterable
    {
        foreach (is_array($paths) ? $paths : [] as $item) {
            yield from is_array($item) ? $item : [];
        }
    }

    /**
     * Map each error-code enum to its configured group, where the document's
     * tag groups list it.
     *
     * @param  mixed  $tagGroups
     * @return array<string, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private function groups(mixed $tagGroups): array
    {
        $listed = is_array($tagGroups) ? array_column($tagGroups, 'name') : [];

        return array_filter(OpenApiExtensionSettings::errorCodeGroups(), static fn (string $group): bool => in_array($group, $listed, true));
    }

    /**
     * Resolve the enum declaring the descriptor's code.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor  $descriptor
     * @return string
     */
    private static function enumOf(ErrorDescriptor $descriptor): string
    {
        $code = $descriptor->source === null ? null : constant($descriptor->source . '::CODE');

        return is_object($code) ? $code::class : ErrorCode::class;
    }

    /**
     * Read the array held under a key of a node, empty when either is not one.
     *
     * @param  mixed  $node
     * @param  string  $key
     * @return array<array-key, mixed>
     */
    private static function arrayAt(mixed $node, string $key): array
    {
        return is_array($node) && is_array($node[$key] ?? null) ? $node[$key] : [];
    }
}
