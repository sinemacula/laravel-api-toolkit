<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\OpenApi\Builder\DeclaredExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\DefinedSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\FilterSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\PathBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\PathParameterBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\QueryExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\QueryParameterBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ResourceSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ScopeSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\SuccessResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\WebhookBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Docs\DocManualAssembler;
use SineMacula\ApiToolkit\OpenApi\Docs\ErrorCodeList;
use SineMacula\ApiToolkit\OpenApi\Docs\OperationDescriptions;
use SineMacula\ApiToolkit\OpenApi\Docs\TagList;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\ExportResult;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorCatalogueReader;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceReader;
use SineMacula\ApiToolkit\OpenApi\OpenApiAssembler;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassNameResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ColumnTypeMapper;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentableRouteFilter;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhookCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\FieldTypeResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseStatusResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteKeySchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ThrowsErrorResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\RoutePatternTranslator;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeMapper;
use SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeResolver;
use SineMacula\ApiToolkit\Query\PageSize;
use SineMacula\ApiToolkit\Repositories\Concerns\ColumnLiteral;
use SineMacula\ApiToolkit\Repositories\Criteria\OperatorRegistry;
use SineMacula\ApiToolkit\Schema\Introspection\SchemaIntrospector;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Concerns\InteractsWithNonPublicMembers;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\ContactController;
use Tests\Fixtures\OpenApi\InternalOnlyTagController;
use Tests\Fixtures\OpenApi\PathExampleController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathOrganizationController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\QueryableTagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the ExportOpenApiComponents use case.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExportOpenApiComponents::class)]
#[CoversClass(ExportResult::class)]
final class ExportOpenApiComponentsTest extends TestCase
{
    use InteractsWithNonPublicMembers;

    /** @var array<class-string, class-string> The default resource map. */
    private const array RESOURCE_MAP = [
        User::class         => UserResource::class,
        Organization::class => OrganizationResource::class,
    ];

    /**
     * Set up each test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SchemaCompiler::clearCache();
    }

    /**
     * Test that the use case returns the assembled document inside its result.
     *
     * @return void
     */
    public function testReturnsTheAssembledDocument(): void
    {
        $result = $this->export();

        self::assertIsString($result->document['openapi']);
        self::assertStringStartsWith('3.2', $result->document['openapi']);
        self::assertArrayHasKey('components', $result->document);
    }

    /**
     * Test that the document carries its composed examples, and a body skipped
     * for want of an undocumented value is reported against the default
     * audience when none, or an empty one, is named.
     *
     * @return void
     */
    public function testComposedExamplesAndSkipsReachTheResult(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);
        $this->router()->get('opaque', [PathExampleController::class, 'opaque']);

        $skipped = 'No example for GET /opaque response 200 in the [public] audience: the value at #/components/schemas/UndocumentedFieldShape/properties/meta is undocumented.';

        foreach ([null, ''] as $audience) {

            $result = $this->export($audience);

            self::assertSame([$skipped], $result->skippedExamples);
            self::assertSame(
                '{"default":{"value":{"data":{"id":1,"label":"string"}}}}',
                json_encode($result->document['paths']['/widget']['get']['responses']['200']['content']['application/json']['examples'], JSON_THROW_ON_ERROR),
            );
        }
    }

    /**
     * Test that each resource schema in the document carries the example its
     * responses hold, a resource only ever nested included, while enum, filter
     * and defined schemas carry none.
     *
     * @return void
     */
    public function testResourceSchemasCarryTheirExample(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index']);
        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);

        $result  = $this->export();
        $schemas = $result->document['components']['schemas'];
        $user    = '{"_type":"users","id":1,"name":"string","email":"string"}';

        self::assertIsArray($schemas);
        self::assertSame('[' . $user . ']', json_encode($schemas['User']['examples'], JSON_THROW_ON_ERROR));
        self::assertSame(
            '{"default":{"value":{"data":' . $user . '}}}',
            json_encode($result->document['paths']['/users/{user}']['get']['responses']['200']['content']['application/json']['examples'], JSON_THROW_ON_ERROR),
        );
        self::assertSame('[{"_type":"organizations","id":1,"name":"string","slug":"string"}]', json_encode($schemas['Organization']['examples'], JSON_THROW_ON_ERROR));

        foreach (['UserStatus', 'UserFilters', 'WidgetShape'] as $name) {
            self::assertIsArray($schemas[$name]);
            self::assertArrayNotHasKey('examples', $schemas[$name]);
        }
    }

    /**
     * Test that the resource count equals the registry when nothing is pruned.
     *
     * @return void
     */
    public function testSummaryResourceCountMatchesTheRegistryWhenNothingIsPruned(): void
    {
        $this->router()->get('users/{user}', [PathResponseSchemaController::class, 'single']);

        $result = $this->export();

        self::assertIsArray($result->document['components']['schemas']);
        self::assertArrayHasKey('User', $result->document['components']['schemas']);
        self::assertArrayHasKey('Organization', $result->document['components']['schemas']);
        self::assertSame(2, $result->resourceCount);
    }

    /**
     * Test that the resource count leaves out the envelope and defined schemas.
     *
     * @return void
     */
    public function testSummaryResourceCountExcludesTheSharedEnvelopeSchemas(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);

        $result = $this->export();

        self::assertIsArray($result->document['components']['schemas']);
        self::assertArrayHasKey('WidgetShape', $result->document['components']['schemas']);
        self::assertSame(0, $result->resourceCount);
    }

    /**
     * Test that each audience counts, and gives an example to, the resources
     * its own document contains.
     *
     * @return void
     */
    public function testSummaryResourceCountMatchesThePrunedAudienceDocument(): void
    {
        $this->registerPublicAndInternalAudiences();

        $resourceMap = [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Tag::class          => QueryableTagResource::class,
        ];

        $public   = $this->export('public', $resourceMap);
        $internal = $this->export('internal', $resourceMap);

        self::assertIsArray($public->document['components']['schemas']);
        self::assertArrayNotHasKey('QueryableTag', $public->document['components']['schemas']);
        self::assertSame(1, $public->resourceCount);

        self::assertIsArray($internal->document['components']['schemas']);
        self::assertArrayHasKey('QueryableTag', $internal->document['components']['schemas']);
        self::assertSame(
            '[{"_type":"queryable_tags","id":1,"name":"string"}]',
            json_encode($internal->document['components']['schemas']['QueryableTag']['examples'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(2, $internal->resourceCount);
    }

    /**
     * Test that the parameter and error example counts reflect the components.
     *
     * @return void
     */
    public function testSummaryParameterAndErrorExampleCountsReflectComponents(): void
    {
        $this->router()->get('users/{user}', [PathResponseSchemaController::class, 'single']);

        $result = $this->export();

        self::assertIsArray($result->document['components']['parameters']);
        self::assertSame(
            count($result->document['components']['parameters']),
            $result->parameterCount,
        );
        self::assertIsArray($result->document['components']['examples']);
        self::assertSame(['Error10001', 'Error10103', 'Error10106'], array_keys($result->document['components']['examples']));
        self::assertSame(3, $result->errorExampleCount);
    }

    /**
     * Test that the operation count sums every verb across every path.
     *
     * @return void
     */
    public function testSummaryOperationCountSumsAcrossPathsAndVerbs(): void
    {
        $router = $this->router();
        $router->get('widget', [PathResponseSchemaController::class, 'widget']);
        $router->match(['PUT', 'PATCH'], 'widgets/{widget}', [PathResponseSchemaController::class, 'widget']);

        self::assertSame(3, $this->export()->operationCount);
    }

    /**
     * Test that the operation count is zero when no route is documented.
     *
     * @return void
     */
    public function testSummaryOperationCountIsZeroWithoutRoutes(): void
    {
        self::assertSame(0, $this->export()->operationCount);
    }

    /**
     * Provide malformed paths documents with the operation count expected.
     *
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function malformedPathsProvider(): iterable
    {
        yield 'paths is absent' => [[], 0];
        yield 'paths is an empty object' => [['paths' => (object) []], 0];
        yield 'path item is not an array' => [['paths' => ['/a' => 'nope', '/b' => ['get' => [], 'post' => []]]], 2];
        yield 'webhooks count beside paths' => [['paths' => ['/a' => ['get' => []]], 'webhooks' => ['user.updated' => ['post' => []], 'user.created' => 'nope']], 2];
        yield 'webhooks alone' => [['paths' => (object) [], 'webhooks' => ['user.updated' => ['post' => []]]], 1];
    }

    /**
     * Test that a non-array paths object or path item counts as nothing.
     *
     * @param  array<string, mixed>  $document
     * @param  int  $expected
     * @return void
     */
    #[DataProvider('malformedPathsProvider')]
    public function testCountOperationsToleratesMalformedPaths(array $document, int $expected): void
    {
        $useCase = (new \ReflectionClass(ExportOpenApiComponents::class))->newInstanceWithoutConstructor();

        self::assertSame($expected, $this->invokeMethod($useCase, 'countOperations', $document));
    }

    /**
     * Test that only query parameter components are counted, so the header
     * parameters webhooks reference are left out.
     *
     * @return void
     */
    public function testParameterCountLeavesOutWebhookHeaders(): void
    {
        $useCase  = (new \ReflectionClass(ExportOpenApiComponents::class))->newInstanceWithoutConstructor();
        $document = ['components' => ['parameters' => [
            'Limit'      => ['name' => 'limit', 'in' => 'query'],
            'Webhook-Id' => ['name' => 'Webhook-Id', 'in' => 'header'],
            'Page'       => ['name' => 'page', 'in' => 'query'],
            'Malformed'  => 'query',
        ]]];

        self::assertSame(2, $this->invokeMethod($useCase, 'countQueryParameters', $document));
    }

    /**
     * Provide documents with an absent or malformed components section.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedComponentsProvider(): iterable
    {
        yield 'components is not an array' => [['components' => 'nope']];
        yield 'section is absent' => [['components' => []]];
        yield 'section is not an array' => [['components' => ['parameters' => 'nope']]];
    }

    /**
     * Test that a missing or non-array components section counts as zero.
     *
     * @param  array<string, mixed>  $document
     * @return void
     */
    #[DataProvider('malformedComponentsProvider')]
    public function testCountComponentsToleratesMalformedSections(array $document): void
    {
        $useCase = (new \ReflectionClass(ExportOpenApiComponents::class))->newInstanceWithoutConstructor();

        self::assertSame(0, $this->invokeMethod($useCase, 'countComponents', $document, 'parameters'));
    }

    /**
     * Test that the API version is in effect throughout an export, so a field
     * required from a version is required in its document and newer ones, and
     * none is in effect afterwards.
     *
     * @return void
     */
    public function testApiVersionIsInEffectThroughoutTheExport(): void
    {
        $hooked = [];

        $this->publishVersions(static function () use (&$hooked): void {
            $hooked[] = ApiVersion::current()->date;
        });

        $required = fn (string $version): mixed => $this->export(apiVersion: $version)
            ->document['paths']['/contacts']['post']['requestBody']['content']['application/json']['schema']['required'];

        self::assertSame(['name'], $required('2026-01-01'));
        self::assertSame(['name', 'phone'], $required('2027-01-01'));
        self::assertSame(['2026-01-01'], $hooked);
        self::assertNull(ApiVersion::find());
    }

    /**
     * Test that an export naming no version is unversioned while versioning is
     * disabled, and of the newest version not retired once enabled, before its
     * date as after it.
     *
     * @return void
     */
    public function testExportWithoutAVersionIsOfTheNewestUnretiredOne(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-01', 'UTC'));
        Config::set('api-toolkit.openapi.api_versions', true);
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01']]);

        self::assertArrayNotHasKey('x-api-versions', $this->export()->document);

        Config::set('api-toolkit.versioning.enabled', true);

        $this->publishVersions(static function (): void {});

        $document = $this->export()->document;

        self::assertSame('2027-01-01', $document['info']['version']);
        self::assertArrayHasKey('x-api-versions', $document);
        self::assertSame(['name', 'phone'], $document['paths']['/contacts']['post']['requestBody']['content']['application/json']['schema']['required']);

        Carbon::setTestNow(Carbon::parse('2027-06-01', 'UTC'));

        self::assertSame('2027-01-01', $this->export()->document['info']['version']);
    }

    /**
     * Test that, with versioning enabled but every version retired or none
     * published, an export naming no version is unversioned.
     *
     * @return void
     */
    public function testExportWithoutAVersionIsUnversionedWhileEveryVersionIsRetired(): void
    {
        Config::set('api-toolkit.openapi.api_versions', true);
        Config::set('api-toolkit.versioning.enabled', true);
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01', 'retired' => true]]);

        self::assertArrayNotHasKey('x-api-versions', $this->export()->document);

        Config::set('api-toolkit.versioning.versions', []);

        self::assertArrayNotHasKey('x-api-versions', $this->export()->document);
    }

    /**
     * Test that an example the downgraded document no longer matches fails the
     * export, naming the version as well as the example.
     *
     * @return void
     */
    public function testExampleMismatchNamesTheApiVersion(): void
    {
        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('contacts.store', static function (array $operation): array {
                $operation['requestBody']['content']['application/json']['examples'] = ['Numbered' => ['value' => ['name' => 1]]];

                return $operation;
            });
        });

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            'In the API version [2026-01-01] document: The declared example [Numbered] for POST /contacts request body in the [public] audience'
                . ' does not match its schema at /name: The data (integer) must match the type: string',
            '/',
        ) . '$/');

        $this->export(apiVersion: '2026-01-01');
    }

    /**
     * Declare a public and an internal audience with their routes.
     *
     * @return void
     */
    private function registerPublicAndInternalAudiences(): void
    {
        assert($this->app !== null);

        $this->app->make(ConfigRepository::class)->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $this->router()->get('organizations', [PathOrganizationController::class, 'index']);
        $this->router()->get('tags', [InternalOnlyTagController::class, 'index']);
    }

    /**
     * Publish a version, and a newer one whose change runs the given document
     * hook, beside a route accepting a contact whose phone the newer requires.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument): void  $onDocument
     * @return void
     */
    private function publishVersions(\Closure $onDocument): void
    {
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [ScriptedChange::class]]]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: $onDocument));
        $this->router()->post('contacts', [ContactController::class, 'store'])->name('contacts.store');
    }

    /**
     * Resolve the application router.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }

    /**
     * Run the use case for the audience, at the API version if any, against
     * real builders.
     *
     * @param  string|null  $audience
     * @param  array<class-string, class-string>  $resourceMap
     * @param  string|null  $apiVersion
     * @return \SineMacula\ApiToolkit\OpenApi\ExportResult
     */
    private function export(?string $audience = null, array $resourceMap = self::RESOURCE_MAP, ?string $apiVersion = null): ExportResult
    {
        $catalogue = $this->makeCatalogue($resourceMap);

        assert($this->app !== null);

        $introspector   = $this->app->make(SchemaIntrospector::class);
        $router         = $this->router();
        $enums          = new EnumSchemaRegistry;
        $definedSchemas = new DefinedSchemaRegistry;
        $references     = new SchemaReferenceResolver(new ClassSchemaResolver($catalogue, $definedSchemas), $enums);

        $errors = new ErrorResponseBuilder(
            new RouteMiddlewareResolver($router),
            new ThrowsErrorResolver(new ClassNameResolver),
            new ResponseHeaderResolver,
            new ErrorExampleBuilder($catalogue),
            ExceptionMap::fromConfig(),
        );

        $assembler = new OpenApiAssembler(
            new ResourceSchemaBuilder(
                $catalogue,
                new FieldTypeResolver($introspector, new ColumnTypeMapper, $enums),
                $introspector,
                new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
            ),
            new QueryParameterBuilder($catalogue, new QueryExampleBuilder($catalogue, new ColumnLiteral($this->app->make(SchemaIntrospector::class)))),
            $errors,
            new PathBuilder(
                new EnvelopeBuilder,
                new RequestBodyResolver(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
                new SecuritySchemeResolver(new SecuritySchemeMapper, new RouteMiddlewareResolver($router)),
                new QueryParameterBuilder($catalogue, new QueryExampleBuilder($catalogue, new ColumnLiteral($this->app->make(SchemaIntrospector::class)))),
                new PathParameterBuilder(
                    $router,
                    new RoutePatternTranslator,
                    new RouteKeySchemaResolver($catalogue, new FieldTypeResolver($introspector, new ColumnTypeMapper, $enums), new RoutePatternTranslator, $enums, $this->app),
                    $enums,
                ),
                $errors,
                new SuccessResponseBuilder(
                    new EnvelopeBuilder,
                    new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, $definedSchemas), new EnvelopeBuilder),
                    new ResponseHeaderResolver,
                    new ResponseStatusResolver,
                ),
                new RouteMiddlewareResolver($router),
                new DeclaredExampleBuilder(new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, $definedSchemas), new EnvelopeBuilder)),
            ),
            new SecuritySchemeResolver(new SecuritySchemeMapper, new RouteMiddlewareResolver($router)),
            new EnumSchemaBuilder,
            $enums,
            new DocManualAssembler,
            $definedSchemas,
            new DefinedSchemaBuilder($references, $definedSchemas, $enums),
            new ErrorExampleBuilder($catalogue),
            new DocumentedRouteCollector($router, $catalogue, new AudienceResolver, new AudienceConfiguration, new DocumentableRouteFilter, new TagResolver),
            new OperationDescriptions,
            new TagList,
            new FilterSchemaBuilder(
                $catalogue,
                new ColumnLiteral($this->app->make(SchemaIntrospector::class)),
                $enums,
                new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
            ),
            new ErrorCodeList($catalogue, new ErrorExampleBuilder($catalogue), $this->app->make(GlobalErrorResolver::class)),
            new DocumentedWebhookCollector($router, new AudienceResolver, new AudienceConfiguration, new TagResolver, new ClassSchemaResolver($catalogue, $definedSchemas)),
            new WebhookBuilder(new ClassSchemaResolver($catalogue, $definedSchemas), $references),
        );

        return (new ExportOpenApiComponents($assembler, $catalogue))->export($audience, $apiVersion);
    }

    /**
     * Build a stubbed catalogue exposing the resource map and the error
     * catalogue.
     *
     * @param  array<class-string, class-string>  $resourceMap
     * @return \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue
     */
    private function makeCatalogue(array $resourceMap): MetadataCatalogue
    {
        assert($this->app !== null);

        $reader   = new QuerySurfaceReader($this->app->make(SchemaIntrospector::class));
        $registry = $this->app->make(OperatorRegistry::class);

        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn($resourceMap);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of($resourceMap));
        $catalogue->method('getOperatorsFor')->willReturnCallback(
            static fn (Capability $capability): array => array_values(array_intersect($capability->defaultOperators(), ['$eq', '$neq'])),
        );
        $catalogue->method('getErrorCatalogue')->willReturn($this->app->make(ErrorCatalogueReader::class)->read());
        $catalogue->method('getPageSize')->willReturn(new PageSize(0, 50));
        $catalogue->method('getQuerySurfaces')->willReturnCallback(static fn (): array => $reader->read($resourceMap, $registry));
        $catalogue->method('getQuerySurface')->willReturnCallback(static function (string $resource, string $model) use ($reader, $resourceMap, $registry): QuerySurfaceDescriptor {

            assert(class_exists($resource) && class_exists($model));

            return $reader->readOne($resource, $model, $resourceMap, $registry);
        });

        return $catalogue;
    }
}
