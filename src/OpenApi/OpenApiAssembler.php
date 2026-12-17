<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi;

use Illuminate\Container\Container;
use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Config\OpenApiWebhookSettings;
use SineMacula\ApiToolkit\Enums\OperationOrder;
use SineMacula\ApiToolkit\OpenApi\Builder\DefinedSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\FilterSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\PathBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\QueryParameterBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ResourceOrder;
use SineMacula\ApiToolkit\OpenApi\Builder\ResourceSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\WebhookBuilder;
use SineMacula\ApiToolkit\OpenApi\Docs\DocManualAssembler;
use SineMacula\ApiToolkit\OpenApi\Docs\ErrorCodeList;
use SineMacula\ApiToolkit\OpenApi\Docs\OperationDescriptions;
use SineMacula\ApiToolkit\OpenApi\Docs\SchemaDescriptions;
use SineMacula\ApiToolkit\OpenApi\Docs\TagGroupList;
use SineMacula\ApiToolkit\OpenApi\Docs\TagList;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleFileAudit;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaNameCollisionGuard;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhookCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\ReachableSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaObjectNormaliser;
use SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeResolver;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\OpenApi\DocumentVersioner;

/**
 * Assembles a per-audience OpenAPI 3.2 document.
 *
 * Schemas are pruned to those the audience's paths and webhooks reach, so an
 * internal resource never leaks into another audience.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class OpenApiAssembler
{
    /** The emitted OpenAPI specification version */
    private const string OPENAPI_VERSION = '3.2.0';

    /** @var \SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder */
    private EnvelopeBuilder $envelopeBuilder;

    /** @var \SineMacula\ApiToolkit\OpenApi\Resolution\ReachableSchemaResolver */
    private ReachableSchemaResolver $reachability;

    /** @var \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration */
    private AudienceConfiguration $audiences;

    /** @var \SineMacula\ApiToolkit\OpenApi\Schema\SchemaObjectNormaliser */
    private SchemaObjectNormaliser $schemaObjects;

    /** @var \SineMacula\ApiToolkit\OpenApi\Docs\TagGroupList */
    private TagGroupList $tagGroups;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ResourceSchemaBuilder  $schemaBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\QueryParameterBuilder  $parameterBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder  $responseBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\PathBuilder  $pathBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeResolver  $security
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder  $enumBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\DocManualAssembler  $manual
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry  $definedSchemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\DefinedSchemaBuilder  $definedSchemaBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder  $errorExamples
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector  $routes
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\OperationDescriptions  $descriptions
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\TagList  $tags
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\FilterSchemaBuilder  $filterBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\ErrorCodeList  $errorCodes
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhookCollector  $webhooks
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\WebhookBuilder  $webhookBuilder
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleFileAudit  $exampleFiles
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\SchemaDescriptions  $schemaDescriptions
     */
    public function __construct(

        /** The builder for resource component schemas. */
        private ResourceSchemaBuilder $schemaBuilder,

        /** The builder for reusable query parameter definitions. */
        private QueryParameterBuilder $parameterBuilder,

        /** The builder of the per-code error-envelope schemas. */
        private ErrorResponseBuilder $responseBuilder,

        /** The builder for the per-audience paths object. */
        private PathBuilder $pathBuilder,

        /** The resolver of referenced security scheme definitions. */
        private SecuritySchemeResolver $security,

        /** The builder for referenced enum component schemas. */
        private EnumSchemaBuilder $enumBuilder,

        /** The registry collecting enum classes referenced by a $ref. */
        private EnumSchemaRegistry $enums,

        /** The assembler of the committed Markdown manual. */
        private DocManualAssembler $manual,

        /** The registry collecting DefinesSchema classes referenced by a $ref. */
        private DefinedSchemaRegistry $definedSchemas,

        /** The builder for referenced DefinesSchema component schemas. */
        private DefinedSchemaBuilder $definedSchemaBuilder,

        /** The builder of the error examples the paths reference. */
        private ErrorExampleBuilder $errorExamples,

        /** The collector of every exported audience's documentable routes. */
        private DocumentedRouteCollector $routes,

        /** The resolver of the operation descriptions. */
        private OperationDescriptions $descriptions,

        /** The builder of the top-level tags list. */
        private TagList $tags,

        /** The builder of each resource's filter document schema. */
        private FilterSchemaBuilder $filterBuilder,

        /** The builder of the x-error-codes extension. */
        private ErrorCodeList $errorCodes,

        /** The collector of every exported audience's webhooks. */
        private DocumentedWebhookCollector $webhooks,

        /** The builder for the per-audience webhooks object. */
        private WebhookBuilder $webhookBuilder,

        /** The audit of the declared response example files. */
        private ExampleFileAudit $exampleFiles = new ExampleFileAudit,

        /** The resolver of the resource schema descriptions. */
        private SchemaDescriptions $schemaDescriptions = new SchemaDescriptions,
    ) {
        $this->envelopeBuilder = new EnvelopeBuilder;
        $this->reachability    = new ReachableSchemaResolver;
        $this->audiences       = new AudienceConfiguration;
        $this->schemaObjects   = new SchemaObjectNormaliser;
        $this->tagGroups       = new TagGroupList($tags);
    }

    /**
     * Assemble the OpenAPI 3.2 document for the given audience, fitted to the
     * given API version, if any.
     *
     * @param  string|null  $audience
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion|null  $version
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ServerConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    public function assemble(?string $audience = null, ?ApiVersion $version = null): array
    {
        return $this->build($audience, $version)->document;
    }

    /**
     * Build the OpenAPI 3.2 document for the given audience, fitted to the
     * given API version, if any, with the key column of each operation's
     * resource model.
     *
     * The description, tag, tag group, schema and example files of every
     * exported audience are audited, so a file describing nothing fails every
     * export.
     *
     * @param  string|null  $audience
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion|null  $version
     * @return \SineMacula\ApiToolkit\OpenApi\AssembledDocument
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ServerConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    public function build(?string $audience = null, ?ApiVersion $version = null): AssembledDocument
    {
        $this->enums->reset();
        $this->definedSchemas->reset();

        $audience  = $audience === null || $audience === '' ? $this->audiences->defaultAudience() : $audience;
        $exported  = $this->audiences->exportedAudiences($audience);
        $routes    = $this->routes->collect($exported, $this->webhooks->collect($exported));
        $versioner = $version === null ? null : Container::getInstance()->make(DocumentVersioner::class, ['version' => $version]);
        $servers   = $this->audiences->serversFor($audience);

        [$served, $sent] = $versioner === null
            ? [$routes->in($audience), $routes->webhooks($audience)]
            : [$versioner->served($routes->in($audience)), $versioner->servedWebhooks($routes->webhooks($audience))];

        $paths    = $this->pathBuilder->build($served, $this->descriptions->for($audience, $routes), $audience, $servers);
        $webhooks = $this->webhookBuilder->build($sent, $this->descriptions->forWebhooks($audience, $routes), $audience);

        $document = [
            'openapi' => self::OPENAPI_VERSION,
            'info'    => [...$this->buildInfo($audience), ...$this->audiences->infoExtensionsFor($audience)],
        ];

        if ($servers !== []) {
            $document['servers'] = $servers;
        }

        $document['paths'] = $paths === [] ? (object) [] : $paths;
        $document += array_filter(['webhooks' => $webhooks]);

        $document['components'] = $this->buildComponents($paths, $audience, $routes, $webhooks !== []);

        $tags = $this->tags->for($audience, $routes);

        if ($tags !== null) {
            $document['tags'] = $tags;
        }

        $tagGroups = $this->tagGroups->for($audience, $routes);

        if ($tagGroups !== null) {
            $document['x-tagGroups'] = $tagGroups;
        }

        if ($versioner === null) {
            $document = $this->pruneSchemas($document);
        } else {

            $operations = (new DocumentedRoutes([$audience => $served], $routes->operationIdsEnabled))->operations($audience);

            $document = $versioner->negotiate($versioner->downgrade($document, $operations, $sent), $operations);
            $document = $versioner->describe($this->pruneSchemas(self::pruneTags($document)), $routes, $audience);
        }

        $document          = $this->withErrorCodes(self::nestTags($document));
        $document['paths'] = self::orderPaths($document['paths']);

        $this->exampleFiles->assert($routes);

        /** @var array<string, mixed> $document */
        $document = $this->schemaObjects->normalise($document);

        return new AssembledDocument($document, self::cursorColumns($served));
    }

    /**
     * Map each operation to the qualified key column of the model its route
     * declares, else serves, the route claiming it as in the paths: a form
     * omitting optional parameters never replaces an earlier route.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>  $routes
     * @return array<string, array<string, string>>
     */
    private static function cursorColumns(array $routes): array
    {
        $columns = [];

        foreach ($routes as $route) {

            $model  = $route->declared['model'] ?? $route->resource['model'] ?? null;
            $column = $model === null ? null : (new $model)->getQualifiedKeyName();
            $claims = $columns[$route->form->path] ?? [];

            foreach ($route->verbs as $verb) {

                if (!$route->form->full && array_key_exists($verb, $claims)) {
                    continue;
                }

                $claims[$verb] = $column;
            }

            $columns[$route->form->path] = $claims;
        }

        return array_filter(array_map(static fn (array $verbs): array => array_filter($verbs, is_string(...)), $columns));
    }

    /**
     * Build the info block for the audience, injecting its Markdown manual.
     *
     * @param  string  $audience
     * @return array<string, mixed>
     */
    private function buildInfo(string $audience): array
    {
        $info = $this->audiences->infoFor($audience);

        $description = $this->composeDescription(
            is_string($info['description'] ?? null) ? $info['description'] : null,
            $this->manual->assemble($audience),
        );

        if ($description === '') {
            unset($info['description']);

            return $info;
        }

        $info['description'] = $description;

        return $info;
    }

    /**
     * Compose the info description from the configured description and the
     * assembled manual.
     *
     * @param  string|null  $configured
     * @param  string  $manual
     * @return string
     */
    private function composeDescription(?string $configured, string $manual): string
    {
        $parts = array_filter(
            [trim($configured ?? ''), trim($manual)],
            static fn (string $part): bool => $part !== '',
        );

        return implode("\n\n", $parts);
    }

    /**
     * Build the components block, its examples and security schemes reduced to
     * those the paths reach, and the webhook header parameters added when the
     * document holds a webhook.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @param  bool  $webhooks
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function buildComponents(array $paths, string $audience, DocumentedRoutes $routes, bool $webhooks): array
    {
        $parameters = $this->parameterBuilder->build();

        $components = [
            'schemas'    => $this->buildSchemas($paths, $audience, $routes),
            'parameters' => $webhooks ? $this->webhookBuilder->withParameters($parameters) : $parameters,
        ];

        $examples = $this->errorExamples->build($paths);

        if ($examples !== []) {
            $components['examples'] = $examples;
        }

        $components['headers'] = $this->envelopeBuilder->buildHeaders();

        $securitySchemes = $this->buildSecuritySchemes($paths);

        if ($securitySchemes !== []) {
            $components['securitySchemes'] = $securitySchemes;
        }

        return $components;
    }

    /**
     * Build the securitySchemes block from the scheme names the paths
     * reference.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @return array<string, array<string, mixed>>
     */
    private function buildSecuritySchemes(array $paths): array
    {
        $schemes = [];

        foreach ($this->referencedSchemeNames($paths) as $name) {
            $schemes[$name] = $this->security->definitionFor($name);
        }

        return $schemes;
    }

    /**
     * Collect the distinct security scheme names referenced across every
     * operation's security requirements.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @return list<string>
     */
    private function referencedSchemeNames(array $paths): array
    {
        $names = [];

        foreach ($this->operations($paths) as $operation) {
            foreach ($this->schemeNamesIn($operation) as $name) {
                $names[$name] = true;
            }
        }

        // A numeric name comes back from the keys as an integer
        return array_map('strval', array_keys($names));
    }

    /**
     * Yield each operation object across the assembled paths.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @return iterable<array<string, mixed>>
     */
    private function operations(array $paths): iterable
    {
        foreach ($paths as $operations) {
            foreach ($operations as $operation) {
                yield $operation;
            }
        }
    }

    /**
     * List the security scheme names named by a single operation's security
     * requirements.
     *
     * @param  array<string, mixed>  $operation
     * @return list<array-key>
     */
    private function schemeNamesIn(array $operation): array
    {
        $names = [];

        foreach ((array) ($operation['security'] ?? []) as $requirement) {
            $names = array_merge($names, array_keys((array) $requirement));
        }

        return $names;
    }

    /**
     * Build the schemas block of every resource, filter, envelope, error,
     * defined and enum schema.
     *
     * Resource and filter schemas are built first so their enum references are
     * registered.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return array<string, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
     */
    private function buildSchemas(array $paths, string $audience, DocumentedRoutes $routes): array
    {
        $resourceSchemas = $this->schemaDescriptions->describe($this->schemaBuilder->build(), $audience, $routes);
        $errorSchemas    = $this->responseBuilder->buildEnvelopeSchemas($paths);
        $envelopeSchemas = $this->envelopeBuilder->buildSchemas();

        $reserved = $this->schemaBuilder->claims();
        $guard    = new SchemaNameCollisionGuard;

        foreach (array_keys($envelopeSchemas) as $name) {
            $guard->claim($reserved, $name, EnvelopeBuilder::class);
        }

        foreach (array_keys($errorSchemas) as $name) {
            $guard->claim($reserved, $name, ErrorResponseBuilder::class);
        }

        $filterSchemas  = $this->filterBuilder->build($reserved);
        $definedSchemas = $this->definedSchemaBuilder->build($reserved);

        return array_replace(
            $resourceSchemas,
            $filterSchemas,
            $envelopeSchemas,
            $errorSchemas,
            $definedSchemas,
            $this->enumBuilder->build($this->enums->classes(), $reserved),
        );
    }

    /**
     * Order the document's paths and their operations as configured.
     *
     * @param  mixed  $paths
     * @return mixed
     */
    private static function orderPaths(mixed $paths): mixed
    {
        return match (OpenApiSettings::operationOrder()) {
            OperationOrder::REGISTRATION => $paths,
            OperationOrder::RESOURCE     => is_array($paths) ? (new ResourceOrder)->apply($paths) : $paths,
        };
    }

    /**
     * Reduce the document's tags and tag groups to those its operations and
     * webhooks use, leaving out a group no longer holding any.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private static function pruneTags(array $document): array
    {
        $used = [...self::usedTags($document['paths']), ...self::usedTags($document['webhooks'] ?? [])];

        /** @var list<array{name: string}> $tags */
        $tags = $document['tags'] ?? [];

        /** @var list<array{name: string, description?: string, tags: list<string>}> $groups */
        $groups = $document['x-tagGroups'] ?? [];
        $groups = array_map(static fn (array $group): array => [...$group, 'tags' => array_values(array_intersect($group['tags'], $used))], $groups);

        $document['tags']        = array_values(array_filter($tags, static fn (array $tag): bool => in_array($tag['name'], $used, true)));
        $document['x-tagGroups'] = array_values(array_filter($groups, static fn (array $group): bool => $group['tags'] !== []));

        return array_filter($document, static fn (mixed $value, int|string $key): bool => $value !== [] || !in_array($key, ['tags', 'x-tagGroups'], true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Nest the document's tags under its tag groups, once pruning has settled
     * which groups and tags remain.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private static function nestTags(array $document): array
    {
        if (!isset($document['x-tagGroups'])) {
            return $document;
        }

        /** @var list<array{name: string}> $tags */
        $tags = $document['tags'] ?? [];

        /** @var list<array{name: string, description?: string, tags: list<string>}> $groups */
        $groups = $document['x-tagGroups'];

        $document['tags'] = TagGroupList::nest($tags, $groups);

        return $document;
    }

    /**
     * List the tags the operations of the paths, or of the webhooks, use.
     *
     * @param  mixed  $paths
     * @return list<string>
     */
    private static function usedTags(mixed $paths): array
    {
        $used = [];

        foreach ((array) $paths as $operations) {
            foreach (array_filter(array_column((array) $operations, 'tags'), is_array(...)) as $tags) {
                array_push($used, ...array_values($tags));
            }
        }

        return array_values(array_filter($used, is_string(...)));
    }

    /**
     * Replace the document's error codes with those its operations document and
     * a request can get before reaching one, while they are exported.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException
     */
    private function withErrorCodes(array $document): array
    {
        unset($document['x-error-codes']);

        if (OpenApiExtensionSettings::shouldExportErrorCodes()) {
            $document += array_filter(['x-error-codes' => $this->errorCodes->for($document)]);
        }

        return $document;
    }

    /**
     * Reduce the document's schemas to those its paths, webhooks and webhook
     * header parameters reach and sort them by name, so their order follows no
     * configuration or build order.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private function pruneSchemas(array $document): array
    {
        /** @var array<string, mixed> $components */
        $components = $document['components'];

        $seed = [is_array($document['paths']) ? $document['paths'] : []];

        if (isset($document['webhooks'])) {
            $seed[] = $document['webhooks'];
            $seed[] = array_intersect_key((array) $components['parameters'], OpenApiWebhookSettings::headers());
        }

        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $components['schemas'];
        $schemas = $this->reachability->reachable($schemas, $seed, $this->sharedSchemaNames());

        ksort($schemas, SORT_STRING);

        $components['schemas']  = $schemas;
        $document['components'] = $components;

        return $document;
    }

    /**
     * List the schema names the shared responses reference, always retained.
     *
     * @return list<string>
     */
    private function sharedSchemaNames(): array
    {
        return array_keys($this->envelopeBuilder->buildSchemas());
    }
}
