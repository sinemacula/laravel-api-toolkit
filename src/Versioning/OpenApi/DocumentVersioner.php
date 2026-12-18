<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\OpenApi;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException;
use SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Contracts\ResolvesPinnedApiVersion;
use SineMacula\ApiToolkit\Versioning\NegotiatedRoutes;
use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fits an audience's OpenAPI document to one API version.
 *
 * The operations the version no longer serves and the webhooks it does not
 * send are left out and every newer change's document hook runs, newest first;
 * the negotiation and, while api-toolkit.openapi.api_versions is on, the
 * published versions are documented afterwards, so no hook reshapes them.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class DocumentVersioner
{
    /** The path prefix under which header components are referenced */
    private const string HEADER_REF_PREFIX = '#/components/headers/';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion  $version
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @param  \SineMacula\ApiToolkit\Versioning\NegotiatedRoutes  $negotiated
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder  $errors
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder  $examples
     */
    public function __construct(

        /** The version the document is fitted to */
        private ApiVersion $version,

        /** The container resolving the changes and the pin resolver */
        private Container $container,

        /** The routes that negotiate a version */
        private NegotiatedRoutes $negotiated,

        /** The builder of the negotiation refusals and their envelopes */
        private ErrorResponseBuilder $errors,

        /** The builder of the refusals' error examples */
        private ErrorExampleBuilder $examples,
    ) {}

    /**
     * List the routes whose operations the version still serves: those a change
     * at or before it does not remove, and every route that negotiates no
     * version.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>  $routes
     * @return list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>
     */
    public function served(array $routes): array
    {
        $removed = $this->removed();

        return array_values(array_filter(
            $routes,
            fn (DocumentedRoute $route): bool => array_intersect(self::names($route), $removed) === [] || !$this->negotiated->includes($route->route),
        ));
    }

    /**
     * List the webhooks the version sends: those sent since it or an older
     * version that no change at or before it removes.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @return list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>
     */
    public function servedWebhooks(array $webhooks): array
    {
        $removed = $this->removed();

        return array_values(array_filter(
            $webhooks,
            fn (DocumentedWebhook $webhook): bool => !in_array($webhook->webhook->name, $removed, true)
                && ($webhook->webhook->since === null || $webhook->webhook->since <= $this->version->date),
        ));
    }

    /**
     * Run the document hook of every change newer than the version, newest
     * first, then add the shared error examples the operations reference.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>  $operations
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @return array<array-key, mixed>
     */
    public function downgrade(array $document, array $operations, array $webhooks = []): array
    {
        $versioned = new VersionedDocument($document, $this->index($operations, $webhooks));

        foreach (array_reverse(VersioningSettings::registry()->changesAfter($this->version)) as $change) {
            $this->change($change)->downgradeOpenApi($versioned);
        }

        return $this->withErrorExamples($versioned->toArray());
    }

    /**
     * Document the version header on every operation that negotiates one, its
     * responses describing the version and the negotiation refusals.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>  $operations
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    public function negotiate(array $document, array $operations): array
    {
        $negotiating = $this->negotiating(is_array($document['paths'] ?? null) ? $document['paths'] : [], $operations);

        if ($negotiating === []) {
            return $document;
        }

        $refusable = VersioningSettings::fallback() === null;
        $required  = $refusable && !$this->container->bound(ResolvesPinnedApiVersion::class);
        $headers   = $this->headers();

        foreach ($negotiating as [$path, $verb, $operation]) {
            $document['paths'][$path][$verb] = $this->negotiation($operation, $required, $refusable, array_keys($headers));
        }

        return $this->withComponents($document, $headers);
    }

    /**
     * Describe the version in the document's info and, while
     * api-toolkit.openapi.api_versions is on, its lifecycle, listing every
     * published version with the notes of the changes it introduced that
     * concern the audience.
     *
     * A change concerns the audience when it names no operation or resource, an
     * operation or webhook the audience documents, or a resource the document
     * holds. Its endpoints are those of the audience's operations and webhooks
     * it names, served or not.
     *
     * @param  array<array-key, mixed>  $document
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @param  string  $audience
     * @return array<array-key, mixed>
     */
    public function describe(array $document, DocumentedRoutes $routes, string $audience): array
    {
        $info = is_array($document['info'] ?? null) ? $document['info'] : [];

        $info['version'] = $this->version->date;

        if (!OpenApiExtensionSettings::shouldExportApiVersions()) {
            unset($document['x-api-versions']);
            $document['info'] = $info;

            return $document;
        }

        if ($this->version->deprecatedAt !== null) {
            $info['x-api-version-deprecated-at'] = $this->version->deprecatedAt;
        }

        if ($this->version->sunsetAt !== null) {
            $info['x-api-version-sunset-at'] = $this->version->sunsetAt;
        }

        $schemas = is_array($document['components']['schemas'] ?? null) ? array_keys($document['components']['schemas']) : [];
        $names   = [VersionChange::EVERY_OPERATION, ...array_merge(...array_map(self::names(...), $routes->in($audience))), ...$routes->webhookNames($audience)];
        $index   = $this->index($routes->operations($audience), $routes->webhooks($audience));

        $document['info']           = $info;
        $document['x-api-versions'] = [];

        foreach (array_reverse(VersioningSettings::registry()->all()) as $published) {

            $changes = array_map($this->change(...), $published->changes);

            $document['x-api-versions'][] = [
                'version'       => $published->date,
                'deprecated_at' => $published->deprecatedAt,
                'sunset_at'     => $published->sunsetAt,
                'retired'       => $published->retired,
                'guide'         => $published->guide,
                'changes'       => array_values(array_map(
                    static fn (VersionChange $change): array => self::note($change, $index),
                    array_filter($changes, static fn (VersionChange $change): bool => self::concerns($change, $names, $schemas)),
                )),
            ];
        }

        return $document;
    }

    /**
     * List the path, verb and body of each documented operation whose route
     * negotiates a version.
     *
     * @param  array<array-key, mixed>  $paths
     * @param  array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>  $operations
     * @return list<array{string, string, array<array-key, mixed>}>
     */
    private function negotiating(array $paths, array $operations): array
    {
        $negotiating = [];

        foreach ($operations as $path => $verbs) {
            foreach ($verbs as $verb => $route) {

                $operation = $paths[$path][$verb] ?? null;

                if (!is_array($operation) || !$this->negotiated->includes($route->route)) {
                    continue;
                }

                $negotiating[] = [$path, $verb, $operation];
            }
        }

        return $negotiating;
    }

    /**
     * Document the negotiation on one operation, its version header required
     * when nothing else assigns a version, and refused for want of one when no
     * fallback stands in.
     *
     * @param  array<array-key, mixed>  $operation
     * @param  bool  $required
     * @param  bool  $refusable
     * @param  list<string>  $headers
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    private function negotiation(array $operation, bool $required, bool $refusable, array $headers): array
    {
        $references = array_combine($headers, array_map(static fn (string $name): array => ['$ref' => self::HEADER_REF_PREFIX . $name], $headers));
        $responses  = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];

        foreach ($responses as $status => $response) {

            if (!is_array($response)) {
                continue;
            }

            $responses[$status]['headers'] = (is_array($response['headers'] ?? null) ? $response['headers'] : []) + $references;
        }

        $refusals = [
            ...$refusable ? [ApiVersionRequiredException::class] : [],
            UnsupportedApiVersionException::class,
            RetiredApiVersionException::class,
        ];

        $operation['parameters'] = [
            ...is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [],
            [
                'name'     => VersioningSettings::header(),
                'in'       => 'header',
                'required' => $required,
                'schema'   => ['type' => 'string', 'const' => $this->version->date],
                'example'  => $this->version->date,
            ],
        ];

        $operation['responses'] = $this->errors->merge($responses, $refusals);

        return $operation;
    }

    /**
     * Add the version's header components, and the error envelopes and examples
     * of the refusals the operations now reference.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<string, array<string, mixed>>  $headers
     * @return array<array-key, mixed>
     */
    private function withComponents(array $document, array $headers): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths      = $document['paths'];
        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        $schemas    = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];

        $components['schemas']  = $schemas + $this->errors->buildEnvelopeSchemas($paths);
        $components['headers']  = [...is_array($components['headers'] ?? null) ? $components['headers'] : [], ...$headers];
        $document['components'] = $components;

        return $this->withErrorExamples($document);
    }

    /**
     * Add the shared example of each error code the operations reference, such
     * as one restored where a change removed an operation's own.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private function withErrorExamples(array $document): array
    {
        /** @var array<string, array<string, mixed>> $paths */
        $paths    = is_array($document['paths'] ?? null) ? $document['paths'] : [];
        $examples = $this->examples->build($paths);

        if ($examples === []) {
            return $document;
        }

        $components = is_array($document['components'] ?? null) ? $document['components'] : [];

        $components['examples'] = array_replace($examples, is_array($components['examples'] ?? null) ? $components['examples'] : []);
        $document['components'] = $components;

        return $document;
    }

    /**
     * Build the headers a response in the version carries, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function headers(): array
    {
        $headers = [
            VersioningSettings::header() => self::header('The API version the response is in.', $this->version->date),
        ];

        if ($this->version->deprecatedAt !== null) {
            $headers['Deprecation'] = self::header(
                'The date the API version is deprecated from, as @ and its Unix time.',
                '@' . CarbonImmutable::parse($this->version->deprecatedAt, 'UTC')->getTimestamp(),
            );
        }

        if ($this->version->sunsetAt !== null) {
            $headers['Sunset'] = self::header('The date the API version stops being served.', CarbonImmutable::parse($this->version->sunsetAt, 'UTC')->toRfc7231String());
        }

        if ($this->version->deprecatedAt !== null && $this->version->guide !== null) {
            $headers['Link'] = self::header(sprintf('Links the guide to migrating off the API version as <%s>; rel="deprecation", beside any other link.', $this->version->guide));
        }

        return $headers;
    }

    /**
     * Build a header component, its value fixed when given and repeated as the
     * example, as generators such as Postman fill a value from it, not const.
     *
     * @param  string  $description
     * @param  string|null  $value
     * @return array<string, mixed>
     */
    private static function header(string $description, ?string $value = null): array
    {
        if ($value === null) {
            return ['description' => $description, 'schema' => ['type' => 'string']];
        }

        return ['description' => $description, 'schema' => ['type' => 'string', 'const' => $value], 'example' => $value];
    }

    /**
     * Index the keys leading to each operation by its route name and its
     * Controller@action, and to each webhook's by its name.
     *
     * @param  array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>  $operations
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @return array<string, list<array{string, string, string}>>
     */
    private function index(array $operations, array $webhooks): array
    {
        $index = [];

        foreach ($operations as $path => $verbs) {
            foreach ($verbs as $verb => $route) {
                foreach (self::names($route) as $name) {
                    $index[$name][] = ['paths', $path, $verb];
                }
            }
        }

        foreach ($webhooks as $webhook) {
            $index[$webhook->webhook->name][] = ['webhooks', $webhook->webhook->name, 'post'];
        }

        return $index;
    }

    /**
     * Build a change's note, its endpoints read from the index.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\VersionChange  $change
     * @param  array<string, list<array{string, string, string}>>  $index
     * @return array<string, mixed>
     */
    private static function note(VersionChange $change, array $index): array
    {
        $endpoints = [];

        foreach ($change->endpoints() as $name) {
            foreach ($index[$name] ?? [] as [, $key, $verb]) {
                $endpoints[] = strtoupper($verb) . ' ' . $key;
            }
        }

        $migration = $change->migration();

        return [
            'kind'        => $change->kind()->value,
            'title'       => $change->title(),
            'description' => $change->description(),
            'endpoints'   => array_values(array_unique($endpoints)),
            'migration'   => $migration === null ? null : ['before' => $migration->before, 'after' => $migration->after],
        ];
    }

    /**
     * Determine whether a change concerns the audience.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\VersionChange  $change
     * @param  list<string>  $names
     * @param  list<array-key>  $schemas
     * @return bool
     */
    private static function concerns(VersionChange $change, array $names, array $schemas): bool
    {
        $operations = [...$change->operations(), ...$change->removesOperations(), ...$change->endpoints()];
        $resources  = array_map(SchemaComponentName::fromResource(...), $change->schemas());

        return ($operations === [] && $resources === [])
            || array_intersect($operations, $names)  !== []
            || array_intersect($resources, $schemas) !== [];
    }

    /**
     * List the operations a change at or before the version removes.
     *
     * @return list<string>
     */
    private function removed(): array
    {
        $removed = [];

        foreach (VersioningSettings::registry()->changesThrough($this->version) as $change) {
            array_push($removed, ...$this->change($change)->removesOperations());
        }

        return $removed;
    }

    /**
     * Return the names a route's operations go by: its route name, if any, and
     * its Controller@action.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @return list<string>
     */
    private static function names(DocumentedRoute $route): array
    {
        return array_values(array_filter([$route->route->getName(), ltrim($route->route->getActionName(), '\\')], is_string(...)));
    }

    /**
     * Resolve a change.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>  $change
     * @return \SineMacula\ApiToolkit\Versioning\VersionChange
     */
    private function change(string $change): VersionChange
    {
        return $this->container->make($change);
    }
}
