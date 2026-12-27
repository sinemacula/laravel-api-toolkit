<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Providers\Registrars;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\ApiQueryParser;
use SineMacula\ApiToolkit\Cache\CacheManager;
use SineMacula\ApiToolkit\Cache\MetadataCacheWriter;
use SineMacula\ApiToolkit\Cache\MetadataGeneration;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Config\LifecycleSettings;
use SineMacula\ApiToolkit\Contracts\ResourceMetadataProvider;
use SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider;
use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\Http\Resources\ResourceMetadataService;
use SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Contracts\ModuleResolver;
use SineMacula\ApiToolkit\OpenApi\Docs\NamespaceModuleResolver;
use SineMacula\ApiToolkit\OpenApi\Metadata\ApiExceptionDiscoverer;
use SineMacula\ApiToolkit\OpenApi\Metadata\ConfigMetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Metadata\Psr4RootMap;
use SineMacula\ApiToolkit\OpenApi\Output\FilesystemDocumentWriter;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\Repositories\Concerns\WritePool;
use SineMacula\ApiToolkit\Repositories\Criteria\OperatorRegistry;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\BetweenOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\ContainsOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\EqualOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\GreaterThanOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\GreaterThanOrEqualOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\InOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\LessThanOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\LessThanOrEqualOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\NotEqualOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\NotNullOperator;
use SineMacula\ApiToolkit\Repositories\Criteria\Operators\NullOperator;
use SineMacula\ApiToolkit\Runtime\RuntimeContext;
use SineMacula\ApiToolkit\Schema\Introspection\IndexEligibilityInspector;
use SineMacula\ApiToolkit\Schema\Introspection\SchemaIntrospector;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateAccessors;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateAggregateColumns;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateBatchedFields;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateComputedFields;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateFieldSelections;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateIndexBacking;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateNeedsColumns;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidatePivotColumns;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateQueryableFields;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateRelationClasses;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateRelationInterfaces;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateRelationLimits;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateRelationMethods;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateRowPerimeterDefaults;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateScopes;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateSearchableFields;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateSearchIndexes;
use SineMacula\ApiToolkit\Schema\Validation\Rules\ValidateSensitiveColumns;
use SineMacula\ApiToolkit\Schema\Validation\SchemaValidator;
use SineMacula\ApiToolkit\Search\Drivers\MySqlNgramSearchDriver;
use SineMacula\ApiToolkit\Search\Drivers\PostgresTrigramSearchDriver;
use SineMacula\ApiToolkit\Search\Drivers\SqliteSearchDriver;
use SineMacula\ApiToolkit\Search\SearchDriverRegistry;
use SineMacula\ApiToolkit\Services\Input\Payload;
use SineMacula\ApiToolkit\Services\ServiceRunner;
use SineMacula\ApiToolkit\Versioning\CurrentApiVersion;

/**
 * Registers the toolkit container bindings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ContainerBindingRegistrar
{
    /**
     * Create a new container binding registrar instance.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @return void
     */
    public function __construct(

        /** The service container to register the bindings on */
        private Container $container,
    ) {}

    /**
     * Register the toolkit container bindings.
     *
     * @return void
     */
    public function register(): void
    {
        $this->registerQueryParser();
        $this->registerResourceMetadataProvider();
        $this->registerSchemaIntrospector();
        $this->registerOperatorRegistry();
        $this->registerSearchDriverRegistry();
        $this->registerSchemaValidator();
        $this->registerWritePool();
        $this->registerCacheManager();
        $this->registerLifecycleRuntime();
        $this->registerOpenApiExporter();
        $this->registerServiceRunner();
        $this->registerPayloadResolution();
        $this->registerCurrentApiVersion();
    }

    /**
     * Bind the API query parser to the service container.
     *
     * @return void
     */
    private function registerQueryParser(): void
    {
        $this->container->scoped(HttpSettings::parserAlias(), fn ($app) => new ApiQueryParser);
    }

    /**
     * Bind the ResourceMetadataProvider to the service container.
     *
     * @return void
     */
    private function registerResourceMetadataProvider(): void
    {
        $this->container->singleton(
            ResourceMetadataProvider::class,
            ResourceMetadataService::class,
        );
    }

    /**
     * Bind the SchemaIntrospectionProvider to the service container.
     *
     * @return void
     */
    private function registerSchemaIntrospector(): void
    {
        $this->container->singleton(
            SchemaIntrospectionProvider::class,
            SchemaIntrospector::class,
        );
    }

    /**
     * Bind the OperatorRegistry to the service container.
     *
     * @return void
     */
    private function registerOperatorRegistry(): void
    {
        $this->container->singleton(OperatorRegistry::class, function (): OperatorRegistry {

            $registry = new OperatorRegistry;

            $operators = [
                '$eq'       => new EqualOperator,
                '$in'       => new InOperator,
                '$neq'      => new NotEqualOperator,
                '$gt'       => new GreaterThanOperator,
                '$ge'       => new GreaterThanOrEqualOperator,
                '$lt'       => new LessThanOperator,
                '$le'       => new LessThanOrEqualOperator,
                '$between'  => new BetweenOperator,
                '$contains' => new ContainsOperator,
                '$null'     => new NullOperator,
                '$notNull'  => new NotNullOperator,
            ];

            foreach ($operators as $token => $operator) {
                $registry->register($token, $operator, ...Capability::admitting($token));
            }

            return $registry;
        });
    }

    /**
     * Bind the SearchDriverRegistry to the service container.
     *
     * Drivers are keyed by the driver name a connection reports; any other
     * connection throws when searched.
     *
     * @return void
     */
    private function registerSearchDriverRegistry(): void
    {
        $this->container->singleton(SearchDriverRegistry::class, function (): SearchDriverRegistry {

            $registry    = new SearchDriverRegistry;
            $eligibility = $this->container->make(IndexEligibilityInspector::class);

            $registry->register('mysql', new MySqlNgramSearchDriver($eligibility));
            $registry->register('pgsql', new PostgresTrigramSearchDriver($eligibility));
            $registry->register('sqlite', new SqliteSearchDriver);

            return $registry;
        });
    }

    /**
     * Bind the SchemaValidator to the service container.
     *
     * @return void
     */
    private function registerSchemaValidator(): void
    {
        $this->container->singleton(SchemaValidator::class, fn (Container $app): SchemaValidator => new SchemaValidator(
            $app->make(SchemaIntrospectionProvider::class),
            new ValidateRelationClasses,
            new ValidateRelationInterfaces,
            new ValidateRelationMethods,
            new ValidateRowPerimeterDefaults,
            new ValidateScopes,
            new ValidateRelationLimits,
            new ValidateComputedFields,
            new ValidateBatchedFields,
            new ValidateAccessors,
            new ValidateFieldSelections,
            new ValidateQueryableFields($app->make(SchemaIntrospectionProvider::class)),
            new ValidateAggregateColumns($app->make(SchemaIntrospectionProvider::class)),
            new ValidateNeedsColumns($app->make(SchemaIntrospectionProvider::class)),
            new ValidateIndexBacking($app->make(SchemaIntrospectionProvider::class), $app->make(IndexEligibilityInspector::class)),
            new ValidatePivotColumns($app->make(SchemaIntrospectionProvider::class)),
            new ValidateSearchableFields,
            new ValidateSearchIndexes($app->make(SearchDriverRegistry::class), $app->make(SchemaIntrospectionProvider::class)),
            new ValidateSensitiveColumns,
        ));
    }

    /**
     * Bind the WritePool to the service container as a scoped singleton.
     *
     * @return void
     */
    private function registerWritePool(): void
    {
        $this->container->scoped(WritePool::class, fn (): WritePool => new WritePool(
            LifecycleSettings::chunkSize(),
            LifecycleSettings::poolLimit(),
            LifecycleSettings::flushStrategy(),
            LifecycleSettings::isFlushTransactional(),
            $this->transactionTracker(...),
        ));
    }

    /**
     * Resolve the transaction tracker bound now, since test helpers rebind it
     * after the write pool is built.
     *
     * @return \Illuminate\Database\DatabaseTransactionsManager|null
     */
    private function transactionTracker(): ?DatabaseTransactionsManager
    {
        $transactions = $this->container->bound('db.transactions') ? $this->container->make('db.transactions') : null;

        return $transactions instanceof DatabaseTransactionsManager ? $transactions : null;
    }

    /**
     * Bind the CacheManager to the service container.
     *
     * @return void
     */
    private function registerCacheManager(): void
    {
        $this->container->singleton(CacheManager::class);
    }

    /**
     * Bind the lifecycle runtime collaborators to the service container.
     *
     * Singletons, so write-time and flush-time share one instance per worker.
     *
     * @return void
     */
    private function registerLifecycleRuntime(): void
    {
        $this->container->singleton(RuntimeContext::class);
        $this->container->singleton(MetadataGeneration::class);
        $this->container->singleton(MetadataCacheWriter::class);
    }

    /**
     * Bind the OpenAPI exporter ports to their default adapters.
     *
     * The enum and defined schema registries are singletons so every resolver
     * shares one collected set per document. The exception map is read from the
     * config on every resolution.
     *
     * @return void
     */
    private function registerOpenApiExporter(): void
    {
        $this->container->bind(ExceptionMap::class, static fn (): ExceptionMap => ExceptionMap::fromConfig());
        $this->container->singleton(MetadataCatalogue::class, ConfigMetadataCatalogue::class);
        $this->container->singleton(DocumentWriter::class, FilesystemDocumentWriter::class);
        $this->container->singleton(ApiExceptionDiscoverer::class, static fn (): ApiExceptionDiscoverer => ApiExceptionDiscoverer::fromComposer(Psr4RootMap::fromRootPackage()));
        $this->container->singleton(ModuleResolver::class, static fn (): NamespaceModuleResolver => new NamespaceModuleResolver(Psr4RootMap::fromComposer()));
        $this->container->singleton(EnumSchemaRegistry::class);
        $this->container->singleton(DefinedSchemaRegistry::class);
    }

    /**
     * Bind the ServiceRunner to the service container as a singleton.
     *
     * @return void
     */
    private function registerServiceRunner(): void
    {
        $this->container->singleton(ServiceRunner::class);
    }

    /**
     * Enable container resolution of concrete Payload subclasses.
     *
     * A type-hinted Payload is hydrated from the current request, like a
     * FormRequest. Explicit parameters or an existing binding bypass the hook.
     *
     * @return void
     */
    private function registerPayloadResolution(): void
    {
        $this->container->beforeResolving(static function (callable|string $abstract, array $parameters, Container $app): void {

            if (!is_string($abstract) || !str_contains($abstract, '\\') || $parameters !== []) {
                return;
            }

            if (!is_subclass_of($abstract, Payload::class) || $app->bound($abstract)) {
                return;
            }

            $app->bind($abstract, static fn (Container $app): Payload => $abstract::from($app->make(Request::class)));
        });
    }

    /**
     * Bind the tracker of the API version in effect as a singleton, so every
     * caller sees the versions set with using().
     *
     * @return void
     */
    private function registerCurrentApiVersion(): void
    {
        $this->container->singleton(CurrentApiVersion::class);
    }
}
