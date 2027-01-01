<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Validator as RequestValidator;
use Opis\JsonSchema\ValidationResult;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Console\ExportOpenApiCommand;
use SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider;
use SineMacula\ApiToolkit\Http\Middleware\PreventRequestsDuringMaintenance;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\PathBuilder;
use SineMacula\ApiToolkit\OpenApi\Docs\DocManualAssembler;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseStatusConflictException;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\ExportResult;
use SineMacula\ApiToolkit\OpenApi\OpenApiAssembler;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Resolution\ReachableSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ServerListValidator;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Concerns\CataloguesFixtureExceptions;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\Enums\TicketPriority;
use Tests\Fixtures\Middleware\RequireSubscription;
use Tests\Fixtures\Models\Article;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\ColumnlessIntrospectionProvider;
use Tests\Fixtures\OpenApi\ConflictingRuleRequestInput;
use Tests\Fixtures\OpenApi\HttpsUrl;
use Tests\Fixtures\OpenApi\KeyedArrayRequestInput;
use Tests\Fixtures\OpenApi\MisdescribedRequestInput;
use Tests\Fixtures\OpenApi\NumericKeyRequestInput;
use Tests\Fixtures\OpenApi\ParityRequestBodyController;
use Tests\Fixtures\OpenApi\PathArticleController;
use Tests\Fixtures\OpenApi\PathBindingController;
use Tests\Fixtures\OpenApi\PathDescribedStatusUserController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathHeaderedUserController;
use Tests\Fixtures\OpenApi\PathInvokableController;
use Tests\Fixtures\OpenApi\PathKeyedArrayController;
use Tests\Fixtures\OpenApi\PathNumericKeyController;
use Tests\Fixtures\OpenApi\PathOperationController;
use Tests\Fixtures\OpenApi\PathOrganizationController;
use Tests\Fixtures\OpenApi\PathParameterExampleController;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\PathRequestBodyController;
use Tests\Fixtures\OpenApi\PathResponseHeaderController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PathResponseStatusController;
use Tests\Fixtures\OpenApi\PathRouteFactsController;
use Tests\Fixtures\OpenApi\PathStatusConflictController;
use Tests\Fixtures\OpenApi\PathStatusUserController;
use Tests\Fixtures\OpenApi\PathTagInternalController;
use Tests\Fixtures\OpenApi\PaymentRequiredException;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\Resources\ArticleResource;
use Tests\Fixtures\Resources\CappedPageUserResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PivotPostResource;
use Tests\Fixtures\Resources\PivotUserResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * End-to-end validity test for the OpenAPI exporter.
 *
 * The emitted document must validate against the official OpenAPI 3.2
 * meta-schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExportOpenApiComponents::class)]
#[CoversClass(ExportOpenApiCommand::class)]
#[CoversClass(OpenApiAssembler::class)]
#[CoversClass(PathBuilder::class)]
#[CoversClass(ReachableSchemaResolver::class)]
#[CoversClass(AudienceConfiguration::class)]
#[CoversClass(DocManualAssembler::class)]
#[CoversClass(ServerListValidator::class)]
final class OpenApiExporterValidityTest extends TestCase
{
    use CataloguesFixtureExceptions, ValidatesOpenApiDocuments, WritesDocsDirectories;

    /** @var list<string> The temporary docs directories to clean up. */
    private array $docsDirs = [];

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

        $this->registerResourceMap();
    }

    /**
     * Tear down each test, removing any temporary docs directories.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->docsDirs as $dir) {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }

        $this->docsDirs = [];

        parent::tearDown();
    }

    /**
     * Test that the docs manual lands in info.description and stays valid.
     *
     * @return void
     */
    public function testDocsManualIsInjectedIntoDescriptionAndStaysValid(): void
    {
        $this->registerUserRoutes();

        $dir = $this->makeDocsDir([
            '20-querying.md'   => "# Advanced Querying\n\nFilter with operators.",
            '30-pagination.md' => "# Pagination\n\nPage through records.",
        ]);

        $this->getConfig()->set('api-toolkit.openapi.docs_path', $dir);

        $document = $this->export()->document;

        self::assertIsString($document['info']['description']);
        self::assertStringContainsString('# Advanced Querying', $document['info']['description']);
        self::assertIsString($document['info']['description']);
        self::assertStringContainsString('# Pagination', $document['info']['description']);
        self::assertIsString($document['info']['description']);
        self::assertLessThan(
            strpos($document['info']['description'], '# Pagination'),
            strpos($document['info']['description'], '# Advanced Querying'),
        );

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document carrying the docs manual must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that a document carrying operation ids, summaries, descriptions and
     * tags stays valid.
     *
     * @return void
     */
    public function testDocumentWithOperationDocumentationValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();
        $this->router()->get('widgets/{widget}', [PathOperationController::class, 'show']);

        $this->getConfig()->set('api-toolkit.openapi.operation_ids', true);
        $this->getConfig()->set('api-toolkit.openapi.tags', ['User']);

        $this->useDocsDirectory([
            'operations/path-fixture.update.md' => "Replaces the user.\n\nSends a **full** representation.",
            'operations/widgets.showcase.md'    => 'Shows a widget.',
            'tags/User.md'                      => 'Accounts and sign-in.',
        ]);

        $document = $this->export()->document;
        $user     = $document['paths']['/users/{user}'];
        $result   = $this->validateDocument($document);

        self::assertSame('path-fixture.update.patch', $user['patch']['operationId']);
        self::assertSame("Replaces the user.\n\nSends a **full** representation.", $user['patch']['description']);
        self::assertSame('Show a widget', $document['paths']['/widgets/{widget}']['get']['summary']);
        self::assertSame([['name' => 'User', 'description' => 'Accounts and sign-in.'], ['name' => 'PathOperation']], $document['tags']);
        self::assertTrue($result->isValid(), 'A document carrying operation documentation must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
    }

    /**
     * Test that a document carrying info and tag extensions stays valid.
     *
     * @return void
     */
    public function testDocumentWithExtensionsValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();

        $this->getConfig()->set('api-toolkit.openapi.info_extensions', ['x-logo' => ['url' => '/logo.png', 'altText' => 'Acme']]);
        $this->getConfig()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-displayName' => 'People', 'x-meta' => (object) []]]);

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);

        self::assertSame(['url' => '/logo.png', 'altText' => 'Acme'], $document['info']['x-logo']);
        self::assertSame('[{"name":"User","x-displayName":"People","x-meta":{}}]', json_encode($document['tags']));
        self::assertTrue($result->isValid(), 'A document carrying extensions must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
    }

    /**
     * Test that the emitted document validates as OpenAPI 3.2.
     *
     * @return void
     */
    public function testEmittedDocumentValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;

        $result = $this->validateDocument($document);

        self::assertTrue(
            $result->isValid(),
            'Emitted document is not valid OpenAPI 3.2: ' . $this->formatErrors($result),
        );
    }

    /**
     * Test that a document carrying configured servers stays valid.
     *
     * @return void
     */
    public function testDocumentWithServersValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();

        $this->getConfig()->set('api-toolkit.openapi.servers', [
            ['url' => 'https://api.example.com', 'description' => 'Production'],
            [
                'url'         => 'https://{region}.api.example.com/{version}',
                'description' => 'Regional',
                'variables'   => [
                    'region'  => ['default' => 'eu', 'enum' => ['eu', 'us'], 'description' => 'The hosting region.'],
                    'version' => ['default' => 'v1'],
                ],
            ],
            ['url' => 'http://localhost:{port}', 'variables' => ['port' => ['default' => '8000']]],
            ['url' => '/', 'variables' => [], 'x-environment' => 'local'],
        ]);
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'  => [],
            'partner' => ['servers' => [['url' => 'https://partners.example.com']]],
        ]);

        foreach (['public' => 4, 'partner' => 1] as $audience => $count) {

            $document = $this->export($audience)->document;
            $result   = $this->validateDocument($document);

            self::assertIsArray($document['servers']);
            self::assertCount($count, $document['servers']);
            self::assertTrue($result->isValid(), 'A document carrying servers must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        }
    }

    /**
     * Test that a document carrying an info summary stays valid, each audience
     * exporting its own.
     *
     * @return void
     */
    public function testDocumentWithAnInfoSummaryValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();

        $this->getConfig()->set('api-toolkit.openapi.info', ['summary' => 'Orders and invoices']);
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'  => [],
            'partner' => ['info' => ['summary' => 'Orders for resellers']],
        ]);

        foreach (['public' => 'Orders and invoices', 'partner' => 'Orders for resellers'] as $audience => $summary) {

            $document = $this->export($audience)->document;
            $result   = $this->validateDocument($document);

            self::assertIsArray($document['info']);
            self::assertSame($summary, $document['info']['summary']);
            self::assertTrue($result->isValid(), 'A document carrying a summary must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        }
    }

    /**
     * Test that a document with domain routes stays valid, every path parameter
     * is in its template, and each path and verb is one operation.
     *
     * @return void
     */
    public function testDocumentWithDomainRoutesValidatesAsOpenApiThreeTwo(): void
    {
        $this->registerUserRoutes();

        RouteFacade::domain('{account}.example.com')->get('projects/{value}', [PathBindingController::class, 'value'])->whereIn('account', ['acme', 'globex']);
        RouteFacade::domain('{status}.example.com')->get('statuses', [PathBindingController::class, 'status']);
        RouteFacade::domain('{user}.example.com')->get('members/{user}', [PathBindingController::class, 'user']);
        RouteFacade::domain('a.example.com')->get('reports', [PathPlainController::class, 'report']);
        RouteFacade::domain('b.example.com')->get('reports', [PathPlainController::class, 'report']);

        $this->getConfig()->set('api-toolkit.openapi.servers', [
            ['url' => 'https://api.example.com/v1', 'description' => 'Production'],
            ['url' => 'http://localhost:{port}', 'variables' => ['port' => ['default' => '8000']]],
        ]);

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);
        $paths    = $document['paths'];

        self::assertIsArray($paths);

        $operations = 0;

        foreach ($paths as $template => $item) {

            self::assertIsArray($item);

            $operations += count($item);

            foreach ($item as $operation) {
                self::assertIsArray($operation);
                $this->assertPathParametersInTemplate((string) $template, $operation);
            }
        }

        $reports = $paths['/reports']['get']['servers'];

        self::assertIsArray($reports);
        self::assertSame(10, $operations);
        self::assertSame(
            ['account' => ['enum' => ['acme', 'globex'], 'default' => 'acme']],
            $paths['/projects/{value}']['get']['servers'][0]['variables'],
        );
        self::assertSame(
            ['https://a.example.com/v1', 'http://a.example.com:{port}', 'https://b.example.com/v1', 'http://b.example.com:{port}'],
            array_column($reports, 'url'),
        );
        self::assertTrue($result->isValid(), 'A document with domain routes must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
    }

    /**
     * Test that a document with optional route parameters stays valid, with a
     * path item per form declaring exactly its template's parameters.
     *
     * @return void
     */
    public function testDocumentWithOptionalRouteParametersValidatesAsOpenApiThreeTwo(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->get('reports/{a?}/{b?}', [PathPlainController::class, 'report'])->name('reports.show');
        $this->router()->get('files/{name}.{ext?}', [PathPlainController::class, 'index']);
        $this->router()->get('{locale?}/news', [PathPlainController::class, 'report']);

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);
        $paths    = $document['paths'];

        self::assertIsArray($paths);
        self::assertSame(['/reports', '/reports/{a}', '/reports/{a}/{b}', '/files/{name}', '/files/{name}.{ext}', '/{locale}/news'], array_keys($paths));

        foreach ($paths as $template => $item) {

            preg_match_all('/\{(\w+)\}/', (string) $template, $names);

            self::assertIsArray($item['get']);
            self::assertSame($names[1], array_column((array) ($item['get']['parameters'] ?? []), 'name'), (string) $template);
        }

        self::assertTrue($result->isValid(), 'A document with optional route parameters must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
    }

    /**
     * Test that the document declares a 3.2.x version and populated components.
     *
     * @return void
     */
    public function testDocumentDeclaresThreeTwoAndPopulatesComponents(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;

        self::assertIsString($document['openapi']);
        self::assertStringStartsWith('3.2', $document['openapi']);

        $components = $document['components'];

        self::assertNotEmpty($components['schemas']);
        self::assertNotEmpty($components['parameters']);
        self::assertNotEmpty($components['examples']);
    }

    /**
     * Test that an audience with no routes emits an empty paths object.
     *
     * An empty array would make the document schema-invalid.
     *
     * @return void
     */
    public function testAudienceWithNoDocumentedRoutesEmitsEmptyPathsObject(): void
    {
        // The partner allowlist has no routes opted in, so it documents nothing
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'  => [],
            'partner' => ['posture' => 'allowlist'],
        ]);

        $document = $this->export('partner')->document;

        self::assertArrayHasKey('paths', $document);
        self::assertSame('{}', json_encode($document['paths']));

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with an empty paths object must validate as OpenAPI 3.2.',
        );
    }

    /**
     * Test that one component schema is emitted per registered resource.
     *
     * @return void
     */
    public function testOneSchemaPerRegisteredResource(): void
    {
        $this->registerUserRoutes();

        $result = $this->export();

        self::assertSame(4, $result->resourceCount);

        $schemas = $result->document['components']['schemas'];

        self::assertIsArray($schemas);

        foreach (['User', 'Organization', 'Post', 'Tag'] as $name) {
            self::assertArrayHasKey($name, $schemas);
        }
    }

    /**
     * Test that an index's filters are JSON content typed by its resource's
     * filter document, which recurses through its groups and relations, and the
     * document stays valid.
     *
     * @return void
     */
    public function testIndexFiltersAreTypedByARecursiveFilterDocument(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'Emitted document is not valid OpenAPI 3.2: ' . $this->formatErrors($result));

        $this->assertReferencesResolve($document);

        /** @var list<array<string, mixed>> $parameters */
        $parameters = $document['paths']['/users']['get']['parameters'];
        $filters    = array_column($parameters, 'content', 'name')['filters'] ?? null;
        $schemas    = $document['components']['schemas'];

        self::assertSame(['application/json' => ['schema' => ['$ref' => '#/components/schemas/UserFilters']]], $filters);
        self::assertSame('#/components/schemas/UserFilters', $schemas['UserFilters']['properties']['$or']['items']['$ref']);
        self::assertSame('#/components/schemas/PostFilters', $schemas['UserFilters']['properties']['posts']['$ref']);
        self::assertSame('#/components/schemas/PostFilters', $schemas['PostFilters']['properties']['$and']['items']['$ref']);
    }

    /**
     * Test that an index takes the shared query parameters and its resource's
     * own filters and order.
     *
     * @return void
     */
    public function testIndexOperationTakesTheSharedParametersAndItsResourcesOwn(): void
    {
        $this->registerUserRoutes();

        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths = $this->export()->document['paths'];

        self::assertSame(
            ['Fields', 'Aggregates', 'filters', 'order', 'Limit', 'Page', 'Cursor', 'Pagination'],
            $this->referencedParameterNames($paths['/users']['get']),
        );
    }

    /**
     * Test that an index over a resource with its own page size bounds exports
     * them inline, and the document stays valid.
     *
     * @return void
     */
    public function testIndexOverALoweredResourceExportsAValidInlineLimit(): void
    {
        $this->getConfig()->set('api-toolkit.resources.resource_map.' . User::class, CappedPageUserResource::class);

        $this->registerUserRoutes();

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'Emitted document is not valid OpenAPI 3.2: ' . $this->formatErrors($result));

        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths  = $document['paths'];
        $limits = array_values(array_filter(
            (array) $paths['/users']['get']['parameters'],
            static fn (mixed $parameter): bool => is_array($parameter) && ($parameter['name'] ?? null) === 'limit',
        ));

        self::assertSame([['type' => 'integer', 'minimum' => 1, 'maximum' => 2, 'default' => 2]], array_column($limits, 'schema'));
        self::assertNotContains('Limit', $this->referencedParameterNames($paths['/users']['get']));
    }

    /**
     * Test that soft-delete visibility reaches only soft-deleting model reads.
     *
     * @return void
     */
    public function testVisibilityReachesOnlyTheReadsOfASoftDeletingModel(): void
    {
        $this->registerUserRoutes();
        $this->registerSoftDeletingRoutes();

        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths = $this->export()->document['paths'];

        self::assertContains('Trashed', $this->referencedParameterNames($paths['/articles']['get']));
        self::assertContains('Trashed', $this->referencedParameterNames($paths['/articles/{article}']['get']));
        self::assertNotContains('Trashed', $this->referencedParameterNames($paths['/users']['get']));
        self::assertNotContains('Trashed', $this->referencedParameterNames($paths['/users/{user}']['get']));
    }

    /**
     * Test that every parameter reference resolves to a defined component.
     *
     * @return void
     */
    public function testEveryParameterReferenceResolvesToAComponent(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;

        /** @var array<string, mixed> $parameters */
        $parameters = $document['components']['parameters'];

        /** @var array<string, array<string, mixed>> $paths */
        $paths = $document['paths'];

        $defined = array_keys($parameters);
        $seen    = 0;

        foreach ($paths as $operations) {
            foreach ($operations as $operation) {

                if (!is_array($operation)) {
                    continue;
                }

                foreach (array_column((array) ($operation['parameters'] ?? []), '$ref') as $reference) {
                    self::assertContains(str_replace('#/components/parameters/', '', (string) $reference), $defined);
                    $seen++;
                }
            }
        }

        self::assertGreaterThan(0, $seen);
    }

    /**
     * Test that every path parameter derivation validates as OpenAPI 3.2.
     *
     * @return void
     */
    public function testTypedPathParametersValidateAsOpenApiThreeTwo(): void
    {
        $this->registerPathParameterRoutes();

        $document = $this->export()->document;
        $result   = $this->validateDocument($document);

        self::assertSame(['type' => 'string', 'format' => 'uuid'], $document['paths']['/tickets/{ticket}']['get']['parameters'][0]['schema']);
        self::assertSame(['type' => 'integer'], $document['paths']['/users/{user}']['get']['parameters'][0]['schema']);
        self::assertSame(['$ref' => '#/components/schemas/UserStatus'], $document['paths']['/statuses/{status}']['get']['parameters'][0]['schema']);
        self::assertSame(['type' => 'string'], $document['paths']['/posts/{blog_post}']['get']['parameters'][0]['schema']);
        self::assertTrue($result->isValid(), 'Typed path parameters must validate as OpenAPI 3.2: ' . $this->formatErrors($result));

        $this->assertReferencesResolve($document);
    }

    /**
     * Test that an enum only a route key references resolves to its component.
     *
     * @return void
     */
    public function testPathOnlyEnumReferenceResolves(): void
    {
        $this->router()->get('priorities/{ticket:priority}', [PathBindingController::class, 'ticket']);

        $document = $this->export()->document;

        self::assertSame(['$ref' => '#/components/schemas/TicketPriority'], $document['paths']['/priorities/{ticket}']['get']['parameters'][0]['schema']);
        self::assertSame(['title' => 'Ticket priority', 'type' => 'string', 'enum' => ['low', 'high']], $document['components']['schemas']['TicketPriority']);

        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a path enum registered by one audience's export does not carry
     * into the next.
     *
     * @return void
     */
    public function testPathEnumDoesNotCarryIntoTheNextAudience(): void
    {
        $this->registerTwoAudiences();

        $this->router()->get('priorities/{ticket:priority}', [PathBindingController::class, 'ticket'])->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $enums = $this->makeApplication()->make(EnumSchemaRegistry::class);

        $this->export('internal');

        self::assertContains(TicketPriority::class, $enums->classes());

        $this->export('public');

        self::assertNotContains(TicketPriority::class, $enums->classes());
    }

    /**
     * Test that every reference in the document resolves to a component.
     *
     * @return void
     */
    public function testEveryReferenceResolvesToAComponentThatExists(): void
    {
        $this->registerUserRoutes();
        $this->registerOrganizationRoute();
        $this->registerTagInternalRoute();

        $this->assertReferencesResolve($this->export()->document);

        // References can only dangle in the per-audience reduced documents
        $this->registerTwoAudiences();

        $this->assertReferencesResolve($this->export('public')->document);
        $this->assertReferencesResolve($this->export('internal')->document);
    }

    /**
     * Test that a relation to an unregistered resource leaves no dangling ref.
     *
     * @return void
     */
    public function testARelationToAnUnregisteredResourceLeavesNoDanglingReference(): void
    {
        $this->registerUserRoutes();

        // Dropping both related resources leaves two relations unbuilt
        $this->getConfig()->set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);

        SchemaCompiler::clearCache();

        $document   = $this->export()->document;
        $properties = $document['components']['schemas']['User']['properties'];

        self::assertIsArray($document['components']['schemas']);
        self::assertArrayNotHasKey('Organization', $document['components']['schemas']);
        self::assertSame(['oneOf' => [['type' => 'object', 'x-undocumented' => true], ['type' => 'null']]], $properties['organization']);

        $this->assertReferencesResolve($document);
        self::assertTrue($this->validateDocument($document)->isValid());
    }

    /**
     * Test that a bounded relation keeps the document valid and a truncated
     * payload validates against its component, within the bound only.
     *
     * @return void
     */
    public function testTruncatedPayloadValidatesAgainstItsComponent(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $pointer  = '/components/schemas/User';
        $stamps   = ['created_at' => '2026-01-01T09:00:00Z', 'updated_at' => '2026-01-02T09:00:00Z'];
        $post     = ['_type' => 'posts', 'id' => 1, 'title' => 'First', 'body' => 'Body', 'published' => true, ...$stamps];
        $user     = [
            '_type'           => 'users',
            'id'              => 1,
            'name'            => 'Ada',
            'email'           => 'ada@example.com',
            'status'          => 'active',
            'organization_id' => null,
            'full_label'      => 'Ada <ada@example.com>',
            'display_label'   => 'Ada <ada@example.com>',
            ...$stamps,
        ];

        self::assertTrue($this->validateDocument($document)->isValid(), $this->formatErrors($this->validateDocument($document)));

        $truncated = $this->validateAgainstExported($document, $pointer, [...$user, 'posts' => array_fill(0, 25, $post), '_truncated' => ['posts']]);

        self::assertTrue($truncated->isValid(), $this->formatErrors($truncated));
        self::assertTrue($this->validateAgainstExported($document, $pointer, $user)->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, [...$user, 'posts' => array_fill(0, 26, $post)])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, [...$user, '_truncated' => ['email']])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, [...$user, '_truncated' => []])->isValid());
    }

    /**
     * Test that pivot columns keep the document valid, and a payload carrying
     * them validates against the relation's items.
     *
     * @return void
     */
    public function testPivotPayloadValidatesAgainstTheRelationItems(): void
    {
        $this->registerUserRoutes();
        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class => PivotUserResource::class,
            Post::class => PivotPostResource::class,
            Tag::class  => TagResource::class,
        ]);

        SchemaCompiler::clearCache();

        $document = $this->export()->document;
        $pointer  = '/components/schemas/PivotPost';
        $stamps   = ['created_at' => '2026-01-01T09:00:00Z', 'updated_at' => '2026-01-02T09:00:00Z'];
        $tag      = ['_type' => 'tags', 'id' => 1, 'name' => 'php', ...$stamps];
        $post     = ['_type' => 'pivot_posts', 'id' => 1, 'title' => 'First'];
        $typed    = [...$tag, 'pivot' => ['role' => 'primary', 'tagged_at' => '2026-01-01T10:00:00.000000Z']];
        $tagProps = $document['components']['schemas']['Tag']['properties'];

        self::assertTrue($this->validateDocument($document)->isValid(), $this->formatErrors($this->validateDocument($document)));
        self::assertIsArray($tagProps);
        self::assertArrayNotHasKey('pivot', $tagProps);
        $rendered = [...$post, 'tags' => [[...$tag, 'pivot' => ['role' => null]]], 'typed_tags' => [$typed, $tag]];

        self::assertTrue($this->validateAgainstExported($document, $pointer, $rendered)->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, [...$post, 'typed_tags' => [[...$tag, 'pivot' => ['role' => 'owner']]]])->isValid());
    }

    /**
     * Test that every error example is referenced, resolves, and validates
     * against the exported envelope of its code.
     *
     * @return void
     */
    public function testErrorExamplesAreReferencedAndValidateAgainstTheirEnvelopes(): void
    {
        $this->catalogueFixtureExceptions();
        $this->registerUserRoutes();
        $this->router()->post('sign-in', [PathRouteFactsController::class, 'signIn'])->middleware(['auth', 'throttle:60,1']);
        $this->router()->post('spend', [PathRouteFactsController::class, 'spend']);

        $document = $this->export()->document;
        $examples = $document['components']['examples'];

        self::assertIsArray($examples);

        $referenced = array_filter(
            $this->collectReferences($document['paths']),
            static fn (string $reference): bool => str_starts_with($reference, '#/components/examples/'),
        );

        sort($referenced);

        self::assertSame(
            ['Error10001', 'Error10101', 'Error10102', 'Error10103', 'Error10105', 'Error10106', 'Error10107', 'Error10108', 'Error10201', 'Error20002'],
            array_keys($examples),
        );
        self::assertSame(422, $examples['Error10201']['value']['error']['status']);
        self::assertSame(array_map(static fn (string $name): string => '#/components/examples/' . $name, array_keys($examples)), $referenced);

        foreach ($examples as $name => $example) {

            self::assertIsArray($example);

            /** @var array<string, mixed> $value */
            $value  = $example['value'];
            $result = $this->validateAgainstExported($document, '/components/schemas/' . $name, $value);

            self::assertTrue($result->isValid(), sprintf('The %1$s example must validate against the %1$s schema: %2$s', $name, $this->formatErrors($result)));
        }

        $this->assertReferencesResolve($document);
        self::assertTrue($this->validateDocument($document)->isValid());
    }

    /**
     * Test that an unannotated timestamp field is inferred as date-time.
     *
     * @return void
     */
    public function testCreatedAtIsEmittedAsADateTimeString(): void
    {
        $this->registerUserRoutes();

        $document  = $this->export()->document;
        $createdAt = $document['components']['schemas']['User']['properties']['created_at'];

        // The column is nullable, so the type-array form is emitted
        self::assertContains('string', (array) $createdAt['type']);
        self::assertSame('date-time', $createdAt['format']);
    }

    /**
     * Test that an opaque compute field is flagged x-undocumented.
     *
     * @return void
     */
    public function testComputeFieldIsFlaggedUndocumented(): void
    {
        $this->registerUserRoutes();

        $document  = $this->export()->document;
        $fullLabel = $document['components']['schemas']['User']['properties']['full_label'];

        self::assertTrue($fullLabel['x-undocumented']);
        self::assertIsArray($fullLabel);
        self::assertArrayNotHasKey('type', $fullLabel);
    }

    /**
     * Test that the shared envelope components are emitted and stay valid.
     *
     * @return void
     */
    public function testEnvelopeComponentsArePresentAndValid(): void
    {
        $document   = $this->export()->document;
        $components = $document['components'];

        self::assertIsArray($components['schemas']);

        foreach (['PaginationMeta', 'PaginationLinks', 'CursorPaginationMeta', 'CursorPaginationLinks'] as $name) {
            self::assertArrayHasKey($name, $components['schemas']);
        }

        self::assertIsArray($components['headers']);
        self::assertArrayHasKey('Total-Count', $components['headers']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'Emitted document with envelope components is not valid OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that each resource schema carries a required `_type` discriminator.
     *
     * @return void
     */
    public function testResourceSchemaCarriesTypeDiscriminator(): void
    {
        $this->registerUserRoutes();

        $user = $this->export()->document['components']['schemas']['User'];

        self::assertSame(['type' => 'string', 'const' => 'users'], $user['properties']['_type']);
        self::assertIsIterable($user['required']);
        self::assertContains('_type', $user['required']);
    }

    /**
     * Test that a to-one relation validates populated or null, and nothing
     * else.
     *
     * @return void
     */
    public function testToOneRelationAdmitsTheRelatedResourceOrNull(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $pointer  = '/components/schemas/User';
        $user     = ['_type' => 'users', 'id' => 1, 'name' => 'Ada'];
        $acme     = ['_type' => 'organizations', 'id' => 1, 'name' => 'Acme', 'slug' => 'acme'];
        $result   = $this->validateAgainstExported($document, $pointer, [...$user, 'organization' => $acme]);

        self::assertTrue($result->isValid(), $this->formatErrors($result));
        self::assertTrue($this->validateAgainstExported($document, $pointer, [...$user, 'organization' => null])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, [...$user, 'organization' => 'Acme'])->isValid());
    }

    /**
     * Test that regenerating after a surface change produces a diff.
     *
     * @return void
     */
    public function testRegenerateAfterChangeShowsADiff(): void
    {
        $this->registerUserRoutes();

        $before = $this->export()->document['components']['schemas']['Organization'];

        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class => UserResource::class,
        ]);

        SchemaCompiler::clearCache();

        $after = $this->export()->document;

        self::assertIsArray($after['components']['schemas']);
        self::assertArrayNotHasKey('Organization', $after['components']['schemas']);
        self::assertNotEmpty($before);

        self::assertTrue(
            $this->validateDocument($after)->isValid(),
            'Regenerated document is not valid OpenAPI 3.2.',
        );
    }

    /**
     * Test that the command writes a valid document and exits zero.
     *
     * @return void
     */
    public function testCommandWritesAValidDocumentWithExitZero(): void
    {
        $this->registerUserRoutes();

        $path = sys_get_temp_dir() . '/api-toolkit-openapi-' . uniqid('', true) . '.json';

        try {

            $exitCode = Artisan::call(ExportOpenApiCommand::class, ['--output' => $path]);

            self::assertSame(0, $exitCode);
            self::assertStringContainsString('Exported 6 operation(s), 4 resource schema(s)', Artisan::output());
            self::assertFileExists($path);

            $contents = file_get_contents($path);

            self::assertIsString($contents);
            self::assertNotSame('', $contents);

            self::assertTrue(
                $this->validateJson($contents)->isValid(),
                'Document written by the command is not valid OpenAPI 3.2.',
            );

        } finally {
            @unlink($path);
        }
    }

    /**
     * Test that registered routes surface as path operations for the audience.
     *
     * @return void
     */
    public function testRoutesSurfaceAsPathOperationsForAudience(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $paths    = $document['paths'];

        self::assertIsArray($paths['/users']);
        self::assertSame(['get', 'post'], array_keys($paths['/users']));
        self::assertIsArray($paths['/users/{user}']);
        self::assertSame(['get', 'put', 'patch', 'delete'], array_keys($paths['/users/{user}']));

        self::assertSame(['User'], $paths['/users']['get']['tags']);
        self::assertIsArray($paths['/users']['get']['responses']);
        self::assertArrayHasKey('200', $paths['/users']['get']['responses']);
        self::assertArrayHasKey(
            'Total-Count',
            $paths['/users']['get']['responses']['200']['headers'],
        );

        // The whole document is validated below, proving the anyOf is valid
        $indexSchema = $paths['/users']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertCount(2, $indexSchema['anyOf']);
        self::assertSame(
            '#/components/schemas/PaginationMeta',
            $indexSchema['anyOf'][0]['properties']['meta']['$ref'],
        );
        self::assertSame(
            '#/components/schemas/CursorPaginationMeta',
            $indexSchema['anyOf'][1]['properties']['meta']['$ref'],
        );
        self::assertIsArray($paths['/users']['post']['responses']);
        self::assertArrayHasKey('201', $paths['/users']['post']['responses']);
        self::assertIsArray($paths['/users/{user}']['delete']['responses']);
        self::assertArrayHasKey('204', $paths['/users/{user}']['delete']['responses']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with path operations must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that every pagination shape validates against the index 200 schema,
     * and that the length-aware meta requires the capped flag.
     *
     * @return void
     */
    public function testIndexSchemaAcceptsEveryPaginationShape(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $user     = [
            '_type'           => 'users',
            'id'              => 1,
            'name'            => 'Ada',
            'email'           => 'ada@example.com',
            'status'          => 'active',
            'organization_id' => null,
            'created_at'      => '2026-01-01T09:00:00Z',
            'updated_at'      => '2026-01-02T09:00:00Z',
            'full_label'      => 'Ada <ada@example.com>',
            'display_label'   => 'Ada <ada@example.com>',
        ];

        $lengthAware = [
            'data'  => [$user],
            'meta'  => ['total' => 30, 'total_capped' => false, 'count' => 1, 'continue' => true],
            'links' => [
                'self'  => 'https://api.example.com/users?page=2',
                'first' => 'https://api.example.com/users?page=1',
                'prev'  => 'https://api.example.com/users?page=1',
                'next'  => 'https://api.example.com/users?page=3',
                'last'  => 'https://api.example.com/users?page=30',
            ],
        ];

        $capped = ['meta' => ['total' => 500000, 'total_capped' => true, 'count' => 1, 'continue' => true]] + $lengthAware;

        $simple = [
            'data'  => [$user],
            'meta'  => ['continue' => true],
            'links' => [
                'self' => 'https://api.example.com/users?page=2',
                'prev' => 'https://api.example.com/users?page=1',
                'next' => 'https://api.example.com/users?page=3',
            ],
        ];

        $cursor = [
            'data'  => [$user],
            'meta'  => ['continue' => false],
            'links' => [
                'self' => 'https://api.example.com/users?cursor=eyJpZCI6MX0',
                'prev' => null,
                'next' => null,
            ],
        ];

        self::assertSame(['total', 'total_capped', 'count', 'continue'], $document['components']['schemas']['PaginationMeta']['required'] ?? null);

        foreach (['length-aware' => $lengthAware, 'capped' => $capped, 'simple' => $simple, 'cursor' => $cursor] as $shape => $page) {

            $result = $this->validateIndexPage($document, $page);

            self::assertTrue(
                $result->isValid(),
                sprintf('A %s page must validate against the index 200 schema: %s', $shape, $this->formatErrors($result)),
            );
        }

        self::assertFalse(
            $this->validateIndexPage($document, ['data' => [$user], 'meta' => ['total' => 30]])->isValid(),
            'A page matching neither pagination shape must be rejected.',
        );
    }

    /**
     * Test that a non-resource route emits a valid x-undocumented operation.
     *
     * @return void
     */
    public function testUndocumentedRouteEmitsValidOperation(): void
    {
        $this->router()->get('status', PathInvokableController::class);

        $document = $this->export()->document;
        $schema   = $document['paths']['/status']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertTrue($schema['properties']['data']['x-undocumented']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with an undocumented operation must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that catch-all and QUERY routes export only the verbs the toolkit
     * documents.
     *
     * @return void
     */
    public function testCatchAllAndQueryRoutesExportOnlyOpenApiOperations(): void
    {
        $this->router()->any('anything', PathInvokableController::class);
        $this->router()->query('search', PathInvokableController::class);

        $document = $this->export()->document;
        $paths    = $document['paths'];

        self::assertIsArray($paths);
        self::assertSame(['/anything'], array_keys($paths));
        self::assertIsArray($paths['/anything']);
        self::assertSame(['get', 'post', 'put', 'patch', 'delete'], array_keys($paths['/anything']));
        $this->assertValidDocument($document);
    }

    /**
     * Test that a declared resource response keeps its referenced component.
     *
     * @return void
     */
    public function testDeclaredResponseSchemaKeepsReferencedResource(): void
    {
        $this->router()->get('single', [PathResponseSchemaController::class, 'single']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/single']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame('#/components/schemas/User', $schema['properties']['data']['$ref']);
        self::assertIsArray($document['components']['schemas']);
        self::assertArrayHasKey('User', $document['components']['schemas']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document referencing a declared response resource must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that a declared response union keeps its referenced component.
     *
     * @return void
     */
    public function testDeclaredResponseUnionKeepsReferencedResource(): void
    {
        $this->router()->get('session', [PathResponseSchemaController::class, 'mixed']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/session']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(
            [['$ref' => '#/components/schemas/User'], ['$ref' => '#/components/schemas/SignedInShape']],
            $schema['properties']['data']['oneOf'],
        );
        self::assertIsArray($document['components']['schemas']);
        self::assertArrayHasKey('User', $document['components']['schemas']);
        self::assertSame(['title' => 'Signed In Shape', ...SignedInShape::schema()], $document['components']['schemas']['SignedInShape']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document declaring a response union must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that a declared single shape exports as a valid component reference.
     *
     * @return void
     */
    public function testDeclaredShapeExportsAsAComponentReference(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);

        $document = $this->export()->document;
        $pointer  = '/paths/~1widget/get/responses/200/content/application~1json/schema';
        $schema   = $document['paths']['/widget']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(['$ref' => '#/components/schemas/WidgetShape'], $schema['properties']['data']);
        self::assertTrue($this->validateAgainstExported($document, $pointer, ['data' => ['id' => 1, 'label' => 'x']])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['data' => ['id' => 1]])->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document declaring a response shape must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a shape's class references export as resolvable components and
     * validate the values they describe.
     *
     * @return void
     */
    public function testShapeClassReferencesExportAsValidComponents(): void
    {
        $this->router()->get('referencing', [PathResponseSchemaController::class, 'referencing']);

        $this->assertReferencingShapeExports($this->export()->document);
    }

    /**
     * Test that a shape's class references keep their components in a versioned
     * document.
     *
     * @return void
     */
    public function testShapeClassReferencesSurviveVersioning(): void
    {
        $this->getConfig()->set('api-toolkit.versioning.enabled', true);
        $this->getConfig()->set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01']]);
        $this->router()->get('referencing', [PathResponseSchemaController::class, 'referencing']);

        $this->assertReferencingShapeExports($this->export()->document);
    }

    /**
     * Test that a discriminated response union stays valid and validates its
     * members.
     *
     * @return void
     */
    public function testDiscriminatedResponseUnionStaysValid(): void
    {
        $this->router()->get('session', [PathResponseSchemaController::class, 'union']);

        $document = $this->export()->document;
        $pointer  = '/paths/~1session/get/responses/200/content/application~1json/schema';
        $data     = $document['paths']['/session']['get']['responses']['200']['content']['application/json']['schema']['properties']['data'];

        self::assertSame([
            'propertyName' => 'status',
            'mapping'      => [
                'signed_in' => '#/components/schemas/SignedInShape',
                'pending'   => '#/components/schemas/PendingSignInShape',
            ],
        ], $data['discriminator']);
        self::assertTrue($this->validateAgainstExported($document, $pointer, ['data' => ['status' => 'pending', 'choices' => []]])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['data' => ['status' => 'pending', 'token' => 'x']])->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document declaring a discriminated union must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a union documented in one audience exports its components there
     * only.
     *
     * @return void
     */
    public function testAudienceUnionComponentsStayInTheirAudience(): void
    {
        $this->registerTwoAudiences();
        $this->router()->get('session', [PathResponseSchemaController::class, 'internalUnion']);

        $public   = $this->export('public')->document['components']['schemas'];
        $internal = $this->export('internal')->document;

        self::assertIsArray($public);
        self::assertArrayNotHasKey('SignedInShape', $public);
        self::assertArrayNotHasKey('MfaChallenge', $public);
        self::assertIsArray($internal['components']['schemas']);
        self::assertArrayHasKey('SignedInShape', $internal['components']['schemas']);
        self::assertArrayHasKey('MfaChallenge', $internal['components']['schemas']);
        $this->assertReferencesResolve($internal);
    }

    /**
     * Test that a write route emits a valid requestBody from its rules.
     *
     * @return void
     */
    public function testWriteRouteEmitsValidRequestBody(): void
    {
        $this->router()->post('articles', [PathRequestBodyController::class, 'store']);

        $document = $this->export()->document;
        $body     = $document['paths']['/articles']['post']['requestBody'];

        $properties = $body['content']['application/json']['schema']['properties'];

        self::assertTrue($body['required']);
        self::assertIsArray($properties);
        self::assertArrayHasKey('title', $properties);
        self::assertSame(['type' => 'string', 'enum' => ['draft', 'published']], $properties['visibility']);
        self::assertSame(['type' => 'integer', 'enum' => [1, 2, 3]], $properties['level']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with a requestBody must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that an update taking its FormRequest after the bound model emits
     * the FormRequest's body.
     *
     * @return void
     */
    public function testUpdateTakingTheBodyAfterTheBoundModelEmitsItsBody(): void
    {
        $this->router()->put('users/{user}', [PathRequestBodyController::class, 'updateBound']);

        $document = $this->export()->document;
        $body     = $document['paths']['/users/{user}']['put']['requestBody'];

        self::assertTrue($body['required']);
        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'name'  => ['type' => 'string', 'maxLength' => 255],
                'email' => ['type' => 'string', 'format' => 'email'],
            ],
            'required' => ['name', 'email'],
        ], $body['content']['application/json']['schema']);

        $this->assertValidDocument($document);
    }

    /**
     * Test that prohibited and unconstrained fields emit valid schemas.
     *
     * @return void
     */
    public function testProhibitedAndUnconstrainedFieldsEmitValidSchemas(): void
    {
        $this->router()->post('accounts', [PathRequestBodyController::class, 'restricted']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/accounts']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(['role'], $schema['required']);
        self::assertSame(
            '{"name":{"type":"string","maxLength":255},"email":false,"role":{"type":"string"},"nickname":{"type":"string"},"zone":{},"labels":{"type":"array","items":{}}}',
            json_encode($schema['properties'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            '[{"if":{"properties":{"name":{"const":"root"}},"required":["name"]},"then":{"properties":{"role":false}}},'
            . '{"if":{"properties":{"name":{"const":"guest"}},"required":["name"]},"else":{"properties":{"nickname":false}}}]',
            json_encode($schema['allOf'], JSON_THROW_ON_ERROR),
        );

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with prohibited and unconstrained fields must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that presence rules emit valid requestBody constraints.
     *
     * @return void
     */
    public function testPresenceRulesEmitValidRequestBodyConstraints(): void
    {
        $this->router()->post('members', [PathRequestBodyController::class, 'presence']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/members']['post']['requestBody']['content']['application/json']['schema'];
        $pointer  = '/paths/~1members/post/requestBody/content/application~1json/schema';
        $uuid     = '7b6f0c1e-5d3a-4c2b-9a8e-1f2d3c4b5a69';

        self::assertSame(['password', 'password_confirmation'], $schema['required']);
        self::assertSame(['pin' => ['pin_repeat'], 'credential' => ['member_id']], $schema['dependentRequired']);
        self::assertSame([
            ['anyOf' => [['required' => ['member_id']], ['required' => ['group_id']]]],
            ['if' => ['required' => ['credential', 'group_id']], 'then' => ['required' => ['address']]],
            ['anyOf' => [['required' => ['email']], ['required' => ['member_id']], ['required' => ['group_id']]]],
        ], $schema['allOf']);
        self::assertSame([['required' => ['id']], ['required' => ['name']]], $schema['properties']['contacts']['items']['anyOf']);

        self::assertTrue($this->validateAgainstExported($document, $pointer, ['password' => 'x', 'password_confirmation' => 'x', 'member_id' => $uuid])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['password' => 'x', 'password_confirmation' => 'x'])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['password' => 'x', 'member_id' => $uuid])->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with presence constraints must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that enum-validated request fields reference enum components.
     *
     * @return void
     */
    public function testRequestEnumFieldsReferenceComponentsListingTheirValues(): void
    {
        $this->router()->post('articles', [PathRequestBodyController::class, 'store']);

        $document   = $this->export()->document;
        $properties = $document['paths']['/articles']['post']['requestBody']['content']['application/json']['schema']['properties'];
        $schemas    = $document['components']['schemas'];

        self::assertSame(['$ref' => '#/components/schemas/UserStatus'], $properties['status']);
        self::assertSame(['anyOf' => [['$ref' => '#/components/schemas/Platform'], ['type' => 'null']]], $properties['platform']);
        self::assertSame(['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']], $schemas['UserStatus']);
        self::assertSame(['title' => 'Platform', 'type' => 'string', 'enum' => ['web', 'mobile_app', 'desktop']], $schemas['Platform']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with enum components must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that only()/except()-narrowed enum fields reference their component
     * beside the values they accept.
     *
     * @return void
     */
    public function testNarrowedEnumRequestFieldsReferenceTheirComponent(): void
    {
        $this->router()->post('articles', [PathRequestBodyController::class, 'store']);

        $document   = $this->export()->document;
        $properties = $document['paths']['/articles']['post']['requestBody']['content']['application/json']['schema']['properties'];
        $schemas    = $document['components']['schemas'];
        $body       = '{"title":"t","email":"a@example.com","password":"secret-pw","password_confirmation":"secret-pw"';

        self::assertSame(['$ref' => '#/components/schemas/UserLevel', 'enum' => [2, 3]], $properties['rank']);
        self::assertSame(['anyOf' => [['$ref' => '#/components/schemas/UserStatus', 'enum' => ['active', 'banned']], ['type' => 'null']]], $properties['standing']);
        self::assertSame(['$ref' => '#/components/schemas/UserStatus', 'enum' => []], $properties['retired']);
        self::assertIsArray($schemas);
        self::assertArrayHasKey('UserLevel', $schemas);
        self::assertArrayHasKey('UserStatus', $schemas);

        self::assertTrue($this->validateRequestBody($document, '/articles', $body . ',"rank":2,"standing":"banned"}')->isValid());
        self::assertFalse($this->validateRequestBody($document, '/articles', $body . ',"rank":1}')->isValid());
        self::assertFalse($this->validateRequestBody($document, '/articles', $body . ',"standing":"inactive"}')->isValid());
        self::assertTrue($this->validateRequestBody($document, '/articles', $body . ',"standing":null}')->isValid());
        self::assertFalse($this->validateRequestBody($document, '/articles', $body . ',"rank":null}')->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with narrowed enum fields must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that enum fields whose type rules accept only some of the enum's
     * values document just those values.
     *
     * @return void
     */
    public function testEnumRequestFieldsDocumentOnlyTheValuesTheirTypeRulesAccept(): void
    {
        $this->router()->post('retyped', [ParityRequestBodyController::class, 'retyped']);

        $document = $this->export()->document;
        $content  = $document['paths']['/retyped']['post']['requestBody']['content']['application/json'];
        $schemas  = $document['components']['schemas'];

        self::assertSame(['type' => 'string', 'enum' => ['1', '2', '3']], $content['schema']['properties']['level']);
        self::assertSame(['$ref' => '#/components/schemas/Magnitude', 'enum' => [0, 1]], $content['schema']['properties']['flag']);
        self::assertSame(['type' => ['integer', 'null'], 'enum' => [null]], $content['schema']['properties']['platform']);
        self::assertSame('{"level":"1","flag":0,"platform":null}', json_encode($content['examples']['default']['value'], JSON_THROW_ON_ERROR));
        self::assertIsArray($schemas);
        self::assertArrayHasKey('Magnitude', $schemas);
        self::assertArrayNotHasKey('UserLevel', $schemas);
        self::assertArrayNotHasKey('Platform', $schemas);

        foreach (['{"level":"2"}', '{"level":"2","flag":0}', '{"level":"2","platform":null}'] as $body) {
            self::assertTrue($this->validateRequestBody($document, '/retyped', $body)->isValid(), $body);
        }

        foreach (['{"level":2}', '{"level":"9"}', '{"level":"2","flag":-3}', '{"level":"2","platform":"desktop"}'] as $body) {
            self::assertFalse($this->validateRequestBody($document, '/retyped', $body)->isValid(), $body);
        }

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with retyped enum fields must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that keyed array fields emit valid request bodies.
     *
     * @return void
     */
    public function testKeyedArrayFieldsEmitValidRequestBodies(): void
    {
        $this->router()->post('keyed', [PathKeyedArrayController::class, 'store']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/keyed']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(
            '{"type":"object","properties":{'
            . '"tags":{"type":["object","array"],"minItems":1,"properties":{"name":{"type":"string"}},"minProperties":1},'
            . '"address":{"type":"object","properties":{"city":{"type":"string"}},"required":["city"]},'
            . '"labels":{"type":["object","array","null"],"properties":{"primary":{},"secondary":{}},"additionalProperties":false,"maxItems":0},'
            . '"items":{}},"required":["tags","address"]}',
            json_encode($schema, JSON_THROW_ON_ERROR),
        );

        $payloads = [
            '{"tags":["a"],"address":{"city":"x"},"labels":null,"items":["a"]}'   => true,
            '{"tags":{"name":"x"},"address":{"city":"x"},"labels":{"primary":1}}' => true,
            '{"tags":["a"],"address":{"city":"x"},"labels":[],"items":[]}'        => true,
            '{"tags":{"name":1},"address":{"city":"x"}}'                          => false,
            '{"tags":["a"],"address":["x"]}'                                      => false,
            '{"tags":["a"],"address":{"city":"x"},"labels":{"other":1}}'          => false,
            '{"tags":["a"],"address":{"city":"x"},"items":{"0":"a"}}'             => true,
            '{"tags":[],"address":{"city":"x"}}'                                  => false,
            '{"tags":{},"address":{"city":"x"}}'                                  => false,
            '{"tags":["a"]}'                                                      => false,
            '{"tags":["a"],"address":null}'                                       => false,
        ];

        foreach ($payloads as $payload => $accepted) {
            self::assertSame($accepted, RequestValidator::make(json_decode($payload, true, 512, JSON_THROW_ON_ERROR), KeyedArrayRequestInput::rules())->passes(), $payload);
            self::assertSame($accepted, $this->validateRequestBody($document, '/keyed', $payload)->isValid(), $payload);
        }

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with keyed array fields must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that numeric rule keys emit valid request bodies.
     *
     * @return void
     */
    public function testNumericRuleKeysEmitValidRequestBodies(): void
    {
        $this->router()->post('numbered', [PathNumericKeyController::class, 'store']);
        $this->router()->post('indexed', [PathNumericKeyController::class, 'indexed']);

        $document = $this->export()->document;
        $numbered = $document['paths']['/numbered']['post']['requestBody']['content']['application/json']['schema'];
        $indexed  = $document['paths']['/indexed']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(
            '{"type":"object","properties":{"0":{"type":"string"},"tags":{"type":["object","array"],"minItems":1,"minProperties":1},'
            . '"meta":{"type":"object","properties":{"0":{"type":"string"}},"required":["0"]}},"required":["0","tags","meta"]}',
            json_encode($numbered, JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            '{"type":"object","properties":{"0":{"type":"string"},"1":{"type":"integer"}},"required":["0"]}',
            json_encode($indexed, JSON_THROW_ON_ERROR),
        );

        $payload = '{"0":"first","tags":["a",1],"meta":{"0":"x"}}';

        self::assertTrue(RequestValidator::make(json_decode($payload, true, 512, JSON_THROW_ON_ERROR), NumericKeyRequestInput::rules())->passes());
        self::assertTrue($this->validateRequestBody($document, '/numbered', $payload)->isValid());
        self::assertFalse($this->validateRequestBody($document, '/numbered', '{"tags":["a"]}')->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with numeric rule keys must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that field descriptions and a rule object's schema reach the
     * exported request body, which stays valid.
     *
     * @return void
     */
    public function testDescribedRequestFieldsAndRuleSchemasEmitValidRequestBody(): void
    {
        $this->router()->post('endpoints', [PathRequestBodyController::class, 'described']);

        $document = $this->export()->document;
        $schema   = $document['paths']['/endpoints']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(
            '{"endpoint":{"type":"string","format":"uri","pattern":"^https:\/\/","description":"The URL deliveries are posted to."},'
            . '"active":{"type":"boolean","description":"Whether deliveries are sent."},'
            . '"headers":{"type":"array","items":{"type":"object","properties":{"name":{"type":"string","description":"The name of the header."}},"required":["name"]},'
            . '"description":"The headers each delivery carries."}}',
            json_encode($schema['properties'], JSON_THROW_ON_ERROR),
        );
        self::assertTrue($this->validateRequestBody($document, '/endpoints', '{"endpoint":"https://example.com"}')->isValid());
        self::assertFalse($this->validateRequestBody($document, '/endpoints', '{"endpoint":"http://example.com"}')->isValid());

        $this->assertValidDocument($document);
    }

    /**
     * Test that a description naming no field its rules declare fails the
     * export.
     *
     * @return void
     */
    public function testDescriptionNamingNoDeclaredFieldFailsTheExport(): void
    {
        $this->router()->post('endpoints', [PathRequestBodyController::class, 'misdescribed']);

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf('The field description [secret] on %s names no field its rules declare.', MisdescribedRequestInput::class));

        $this->export();
    }

    /**
     * Test that a rule object contradicting its field's rules fails the export.
     *
     * @return void
     */
    public function testRuleObjectContradictingItsFieldFailsTheExport(): void
    {
        $this->router()->post('contacts', [PathRequestBodyController::class, 'conflicting']);

        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of the rule [%s] on the field [contact] of %s sets [format] to a value its rules already set otherwise.',
            HttpsUrl::class,
            ConflictingRuleRequestInput::class,
        ));

        $this->export();
    }

    /**
     * Test that a route excluded from an audience is absent from its paths.
     *
     * @return void
     */
    public function testAudienceScopingFiltersRoutesBetweenAudiences(): void
    {
        $this->registerTwoAudiences();
        $this->registerOrganizationRoute();
        $this->registerTagInternalRoute();

        $public = $this->export('public')->document['paths'];

        self::assertIsArray($public);
        self::assertArrayHasKey('/organizations', $public);
        self::assertArrayNotHasKey('/tags', $public);

        $internal = $this->export('internal')->document['paths'];

        self::assertIsArray($internal);
        self::assertArrayHasKey('/organizations', $internal);
        self::assertArrayHasKey('/tags', $internal);
    }

    /**
     * Test that audience schemas are filtered to reachable resources.
     *
     * @return void
     */
    public function testAudienceSchemasAreFilteredToReachableResources(): void
    {
        $this->registerTwoAudiences();
        $this->registerOrganizationRoute();
        $this->registerTagInternalRoute();

        $public = $this->export('public')->document['components']['schemas'];

        self::assertIsArray($public);
        self::assertArrayHasKey('Organization', $public);
        self::assertArrayNotHasKey('Tag', $public);
        self::assertArrayNotHasKey('User', $public);

        $internal = $this->export('internal')->document['components']['schemas'];

        self::assertIsArray($internal);
        self::assertArrayHasKey('Tag', $internal);
        self::assertArrayHasKey('Organization', $internal);
    }

    /**
     * Test that the shared pagination schemas and the referenced error
     * envelopes survive audience filtering.
     *
     * @return void
     */
    public function testSharedSchemasSurviveAudienceFiltering(): void
    {
        $this->registerOrganizationRoute();

        $schemas = $this->export('public')->document['components']['schemas'];

        self::assertIsArray($schemas);

        foreach (['PaginationMeta', 'PaginationLinks', 'CursorPaginationMeta', 'CursorPaginationLinks', 'Error10001'] as $name) {
            self::assertArrayHasKey($name, $schemas);
        }

        self::assertArrayNotHasKey('User', $schemas);
        self::assertArrayNotHasKey('Post', $schemas);
        self::assertArrayNotHasKey('Tag', $schemas);
    }

    /**
     * Test that --all writes one valid document per configured audience.
     *
     * @return void
     */
    public function testCommandAllFlagWritesOneDocumentPerAudience(): void
    {
        $this->registerTwoAudiences();
        $this->registerOrganizationRoute();
        $this->registerTagInternalRoute();

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = $this->audiencePath($base, 'public');
        $internal = $this->audiencePath($base, 'internal');

        try {

            $exitCode = Artisan::call(ExportOpenApiCommand::class, ['--output' => $base, '--all' => true]);

            self::assertSame(0, $exitCode);
            self::assertFileExists($public);
            self::assertFileExists($internal);

            $publicPaths   = $this->decodePaths($public);
            $internalPaths = $this->decodePaths($internal);

            self::assertArrayHasKey('/organizations', $publicPaths);
            self::assertArrayNotHasKey('/tags', $publicPaths);
            self::assertArrayHasKey('/tags', $internalPaths);

            self::assertTrue($this->validateJson($this->read($public))->isValid(), 'The public document must be valid.');
            self::assertTrue($this->validateJson($this->read($internal))->isValid(), 'The internal document must be valid.');

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that --audience exports the named audience to the resolved path.
     *
     * @return void
     */
    public function testCommandExportsNamedAudienceToResolvedPath(): void
    {
        $this->registerTwoAudiences();
        $this->registerOrganizationRoute();
        $this->registerTagInternalRoute();

        $path = sys_get_temp_dir() . '/api-toolkit-named-' . uniqid('', true) . '.json';

        try {

            $exitCode = Artisan::call(ExportOpenApiCommand::class, ['--output' => $path, '--audience' => 'internal']);

            self::assertSame(0, $exitCode);
            self::assertFileExists($path);

            self::assertArrayHasKey('/tags', $this->decodePaths($path));

        } finally {
            @unlink($path);
        }
    }

    /**
     * Test that an unknown audience fails with a clear error and non-zero exit.
     *
     * @return void
     */
    public function testCommandFailsOnUnknownAudience(): void
    {
        $this->registerUserRoutes();

        $exitCode = Artisan::call(ExportOpenApiCommand::class, ['--audience' => 'nonexistent']);

        self::assertNotSame(0, $exitCode);
        self::assertStringContainsString('Unknown audience', Artisan::output());
    }

    /**
     * Test that an authenticated route emits valid security components.
     *
     * @return void
     */
    public function testAuthenticatedRouteEmitsValidSecurity(): void
    {
        $this->configureGuards();
        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('auth:api,admin');

        $document = $this->export()->document;

        self::assertSame(
            [['bearerAuth' => []], ['basicAuth' => []]],
            $document['paths']['/users']['get']['security'],
        );

        $schemes = $document['components']['securitySchemes'];

        self::assertSame(['type' => 'http', 'scheme' => 'bearer'], $schemes['bearerAuth']);
        self::assertSame(['type' => 'http', 'scheme' => 'basic'], $schemes['basicAuth']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document with security requirements must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Test that the resource REST responses survive full assembly.
     *
     * @return void
     */
    public function testResourceResponseBodiesSurviveAssembly(): void
    {
        $this->registerUserRoutes();

        $paths    = $this->export()->document['paths'];
        $envelope = (new EnvelopeBuilder)->singleEnvelope('#/components/schemas/User');

        self::assertSame(
            $envelope,
            $paths['/users/{user}']['get']['responses']['200']['content']['application/json']['schema'],
        );
        self::assertSame(
            $envelope,
            $paths['/users']['post']['responses']['201']['content']['application/json']['schema'],
        );

        $destroy = $paths['/users/{user}']['delete']['responses']['204'];

        self::assertSame(['description' => 'The resource was deleted.'], $destroy);
        self::assertArrayNotHasKey('content', $destroy);
    }

    /**
     * Test that @throws-derived error responses survive assembly.
     *
     * @return void
     */
    public function testThrowsDerivedErrorResponsesSurviveAssembly(): void
    {
        $this->registerUserRoutes();

        $paths = $this->export()->document['paths'];

        $notFound = $paths['/users/{user}']['get']['responses']['404']['content']['application/json'];

        self::assertSame('#/components/schemas/Error10103', $notFound['schema']['$ref']);
        self::assertSame(['Error10103' => ['$ref' => '#/components/examples/Error10103']], $notFound['examples']);

        $conflict = $paths['/users']['post']['responses']['409']['content']['application/json'];

        self::assertSame('#/components/schemas/Error10108', $conflict['schema']['$ref']);
        self::assertSame(['Error10108' => ['$ref' => '#/components/examples/Error10108']], $conflict['examples']);
    }

    /**
     * Test that a status carrying two codes is a oneOf of their envelopes and
     * the document stays valid.
     *
     * @return void
     */
    public function testStatusCarryingTwoCodesIsAOneOfAndStaysValid(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;

        self::assertSame(
            ['oneOf' => [['$ref' => '#/components/schemas/Error10106'], ['$ref' => '#/components/schemas/Error10201']]],
            $document['paths']['/users']['get']['responses']['422']['content']['application/json']['schema'],
        );
        self::assertSame(10201, $document['components']['schemas']['Error10201']['properties']['error']['properties']['code']['const']);

        $this->assertValidDocument($document);
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a route middleware's thrown exception survives assembly and the
     * document stays valid.
     *
     * @return void
     */
    public function testMiddlewareThrowsSurviveAssemblyAndStayValid(): void
    {
        $this->catalogueFixtureExceptions();
        $this->router()->middlewareGroup('billing', [RequireSubscription::class]);
        $this->router()->get('reports', [PathRouteFactsController::class, 'report'])->middleware('billing');

        $document = $this->export()->document;
        $response = $document['paths']['/reports']['get']['responses']['402'];

        self::assertIsArray($response['headers']);
        self::assertSame(['Error20003' => ['$ref' => '#/components/examples/Error20003']], $response['content']['application/json']['examples']);
        self::assertSame(['X-Upgrade-Url'], array_keys($response['headers']));
        self::assertSame(402, $document['components']['examples']['Error20003']['value']['error']['status']);

        $result = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'A document carrying middleware errors must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a middleware naming an uncatalogued code fails the export.
     *
     * @return void
     */
    public function testMiddlewareNamingAnUncataloguedCodeFailsTheExport(): void
    {
        $this->router()->get('reports', [PathRouteFactsController::class, 'report'])->middleware(RequireSubscription::class);

        $this->expectException(ErrorCatalogueMismatchException::class);
        $this->expectExceptionMessage(sprintf(
            'The error code 20003 of [%s] is not in the error catalogue; add its namespace to api-toolkit.openapi.exception_namespaces.',
            PaymentRequiredException::class,
        ));

        $this->export();
    }

    /**
     * Test that declared response headers survive assembly and stay valid.
     *
     * @return void
     */
    public function testDeclaredResponseHeadersSurviveAssemblyAndStayValid(): void
    {
        $this->router()->post('sign-in', [PathResponseHeaderController::class, 'signIn']);
        $this->router()->post('quota', [PathResponseHeaderController::class, 'quota'])->middleware('throttle:60,1');
        $this->router()->get('headered-users', [PathHeaderedUserController::class, 'index']);
        $this->router()->delete('headered-users/{user}', [PathHeaderedUserController::class, 'destroy']);
        $this->router()->get('maintained', [PathPlainController::class, 'index'])->middleware(PreventRequestsDuringMaintenance::class);

        $document = $this->export()->document;
        $paths    = $document['paths'];

        self::assertIsArray($paths['/sign-in']['post']['responses']['200']['headers']);
        self::assertSame(['Set-Cookie', 'X-Session-Id'], array_keys($paths['/sign-in']['post']['responses']['200']['headers']));
        self::assertIsArray($paths['/sign-in']['post']['responses']['429']['headers']);
        self::assertSame(['Retry-After'], array_keys($paths['/sign-in']['post']['responses']['429']['headers']));
        self::assertIsArray($paths['/quota']['post']['responses']['429']['headers']);
        self::assertSame(
            ['retry-after', 'X-Quota-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'],
            array_keys($paths['/quota']['post']['responses']['429']['headers']),
        );

        foreach (['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $name) {
            self::assertSame(['type' => 'integer', 'minimum' => 0], $paths['/quota']['post']['responses']['429']['headers'][$name]['schema']);
        }

        self::assertSame(['anyOf' => [
            ['type' => 'integer', 'minimum' => 0],
            [
                'type'    => 'string',
                'pattern' => '^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$',
            ],
        ]], $paths['/maintained']['get']['responses']['503']['headers']['Retry-After']['schema']);

        self::assertIsArray($paths['/headered-users']['get']['responses']['200']['headers']);
        self::assertSame(['Total-Count', 'Link'], array_keys($paths['/headered-users']['get']['responses']['200']['headers']));
        self::assertIsArray($paths['/headered-users/{user}']['delete']['responses']['204']['headers']);
        self::assertSame(['X-Deleted-At'], array_keys($paths['/headered-users/{user}']['delete']['responses']['204']['headers']));
        self::assertIsArray($paths['/sign-in']['post']['responses']['409']);
        self::assertArrayNotHasKey('headers', $paths['/sign-in']['post']['responses']['409']);

        $result = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'A document carrying declared headers must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that declared response statuses survive assembly and stay valid.
     *
     * @return void
     */
    public function testDeclaredResponseStatusesSurviveAssemblyAndStayValid(): void
    {
        $this->router()->get('status-users', [PathStatusUserController::class, 'index']);
        $this->router()->put('status-users/{user}', [PathStatusUserController::class, 'update']);
        $this->router()->delete('status-users/{user}', [PathStatusUserController::class, 'destroy']);
        $this->router()->delete('sessions', [PathResponseStatusController::class, 'destroyAll']);
        $this->router()->post('jobs', [PathResponseStatusController::class, 'queue']);
        $this->router()->post('reset', [PathResponseStatusController::class, 'reset']);

        $document = $this->export()->document;
        $paths    = $document['paths'];

        self::assertIsArray($paths['/status-users/{user}']['put']['responses']['204']);
        self::assertSame(['description', 'headers'], array_keys($paths['/status-users/{user}']['put']['responses']['204']));
        self::assertIsArray($paths['/status-users/{user}']['put']['responses']);
        self::assertArrayNotHasKey('200', $paths['/status-users/{user}']['put']['responses']);
        self::assertSame(
            [['name' => 'user', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'string']],
            $paths['/status-users/{user}']['put']['parameters'],
        );
        self::assertIsArray($paths['/sessions']['delete']['responses']['204']);
        self::assertSame(['description', 'headers'], array_keys($paths['/sessions']['delete']['responses']['204']));
        self::assertIsArray($paths['/sessions']['delete']['responses']);
        self::assertArrayNotHasKey('200', $paths['/sessions']['delete']['responses']);
        self::assertIsArray($paths['/reset']['post']['responses']['205']);
        self::assertSame(['description', 'headers'], array_keys($paths['/reset']['post']['responses']['205']));
        self::assertSame(
            ['$ref' => '#/components/schemas/WidgetShape'],
            $paths['/jobs']['post']['responses']['202']['content']['application/json']['schema']['properties']['data'],
        );
        self::assertIsArray($paths['/status-users']['get']['responses']['206']['headers']);
        self::assertSame(['Total-Count', 'X-Request-Id'], array_keys($paths['/status-users']['get']['responses']['206']['headers']));
        self::assertIsArray($paths['/status-users/{user}']['delete']['responses']['200']);
        self::assertArrayHasKey('content', $paths['/status-users/{user}']['delete']['responses']['200']);

        $result = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'A document carrying declared statuses must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that declared response descriptions survive the export and stay
     * valid.
     *
     * @return void
     */
    public function testDeclaredResponseDescriptionsSurviveTheExport(): void
    {
        $this->router()->post('exports', [PathResponseStatusController::class, 'export']);
        $this->router()->delete('sessions/current', [PathResponseStatusController::class, 'signOut']);
        $this->router()->post('sessions/refresh', [PathResponseStatusController::class, 'refresh']);
        $this->router()->get('described-users/{user}', [PathDescribedStatusUserController::class, 'show']);
        $this->router()->put('described-users/{user}', [PathDescribedStatusUserController::class, 'update']);

        $document = $this->export()->document;
        $paths    = $document['paths'];

        self::assertSame('The export was queued.', $paths['/exports']['post']['responses']['202']['description']);
        self::assertSame('The session was ended.', $paths['/sessions/current']['delete']['responses']['204']['description']);
        self::assertSame('The session was refreshed.', $paths['/sessions/refresh']['post']['responses']['200']['description']);
        self::assertSame('The user as last saved.', $paths['/described-users/{user}']['get']['responses']['200']['description']);
        self::assertSame('The change was queued.', $paths['/described-users/{user}']['put']['responses']['202']['description']);

        $result = $this->validateDocument($document);

        self::assertTrue($result->isValid(), 'A document carrying declared descriptions must validate as OpenAPI 3.2: ' . $this->formatErrors($result));
        $this->assertReferencesResolve($document);
    }

    /**
     * Test that a body declared beside a no-content status fails the export.
     *
     * @return void
     */
    public function testNoContentStatusBesideABodyFailsTheExport(): void
    {
        $this->router()->put('status-users/{user}', [PathStatusConflictController::class, 'update']);

        $this->expectException(ResponseStatusConflictException::class);
        $this->expectExceptionMessage(sprintf(
            'The 204 status declared for %s::update answers with no content and cannot carry a #[ResponseSchema] body',
            PathStatusConflictController::class,
        ));

        $this->export();
    }

    /**
     * Test that the baseline error statuses attach per REST action.
     *
     * @return void
     */
    public function testBaselineErrorStatusesAttachPerAction(): void
    {
        $this->router()->group(['middleware' => 'auth'], function (): void {
            $this->registerUserRoutes();
        });

        $paths = $this->export()->document['paths'];

        self::assertIsArray($paths['/users']['get']['responses']);
        self::assertSame([200, 401, 403, 422, 500], array_keys($paths['/users']['get']['responses']));
        self::assertIsArray($paths['/users']['post']['responses']);
        self::assertSame([201, 401, 403, 409, 422, 500], array_keys($paths['/users']['post']['responses']));
        self::assertIsArray($paths['/users/{user}']['get']['responses']);
        self::assertSame([200, 401, 403, 404, 422, 500], array_keys($paths['/users/{user}']['get']['responses']));
        self::assertIsArray($paths['/users/{user}']['put']['responses']);
        self::assertSame([200, 401, 403, 404, 422, 500], array_keys($paths['/users/{user}']['put']['responses']));
        self::assertIsArray($paths['/users/{user}']['delete']['responses']);
        self::assertSame([204, 401, 403, 404, 500], array_keys($paths['/users/{user}']['delete']['responses']));
    }

    /**
     * Test that a to-many relation emits an array of references.
     *
     * @return void
     */
    public function testToManyRelationEmitsArrayOfReferencesAndKeepsChild(): void
    {
        $this->registerUserRoutes();

        $document = $this->export()->document;
        $posts    = $document['components']['schemas']['User']['properties']['posts'];

        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Post'], 'maxItems' => 25],
            $posts,
        );

        self::assertIsArray($document['components']['schemas']);
        self::assertArrayHasKey('Post', $document['components']['schemas']);
    }

    /**
     * Test that a nullable field emits the 2020-12 nullable type union.
     *
     * @return void
     */
    public function testNullableFieldEmitsTypeUnion(): void
    {
        $this->registerUserRoutes();

        $document  = $this->export()->document;
        $createdAt = $document['components']['schemas']['User']['properties']['created_at'];

        self::assertSame(['string', 'null'], $createdAt['type']);
        self::assertSame('date-time', $createdAt['format']);
    }

    /**
     * Test that the export runs without live column introspection.
     *
     * @return void
     */
    public function testExportSurvivesWithoutColumnIntrospection(): void
    {
        $this->registerUserRoutes();

        $inner = $this->makeApplication()->make(SchemaIntrospectionProvider::class);

        $this->makeApplication()->instance(
            SchemaIntrospectionProvider::class,
            new ColumnlessIntrospectionProvider($inner),
        );

        SchemaCompiler::clearCache();

        $document = $this->export()->document;
        $schemas  = $document['components']['schemas'];

        self::assertSame(['type' => 'boolean'], $schemas['Post']['properties']['published']);

        self::assertSame([
            'type'            => ['string', 'null'],
            'format'          => 'date-time',
            'examples'        => ['2025-01-01T00:00:00+00:00'],
            'x-query-surface' => ['sort' => ['key' => 'created_at', 'indexed' => true]],
        ], $schemas['User']['properties']['created_at']);

        // A backed-enum cast still references its emitted named component
        self::assertSame([
            '$ref'            => '#/components/schemas/UserStatus',
            'x-query-surface' => [
                'filter' => [
                    'key'        => 'status',
                    'capability' => 'enum',
                    'operators'  => ['$eq', '$in', '$neq', '$null', '$notNull'],
                ],
                'sort' => ['key' => 'status', 'indexed' => true],
            ],
        ], $schemas['User']['properties']['status']);
        self::assertSame(['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']], $schemas['UserStatus']);

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document exported without column introspection must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
    }

    /**
     * Create a temporary docs directory seeded with the files.
     *
     * @param  array<string, string>  $files
     * @return string
     */
    private function makeDocsDir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/api-toolkit-docs-' . uniqid('', true);

        mkdir($dir);

        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/' . $name, $contents);
        }

        $this->docsDirs[] = $dir;

        return $dir;
    }

    /**
     * Configure the auth guards the security derivation reads drivers from.
     *
     * @return void
     */
    private function configureGuards(): void
    {
        $config = $this->getConfig();

        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.api', ['driver' => 'jwt']);
        $config->set('auth.guards.admin', ['driver' => 'basic']);
    }

    /**
     * Assert the referencing shape's document references the enum, nested shape
     * and resource components, lists the narrowed enum's values beside its
     * reference and validates a payload by them.
     *
     * @param  array<string, mixed>  $document
     * @return void
     */
    private function assertReferencingShapeExports(array $document): void
    {
        $schemas = $document['components']['schemas'];
        $pointer = '/paths/~1referencing/get/responses/200/content/application~1json/schema';
        $payload = ['method' => 'email', 'choices' => ['sms'], 'widget' => ['id' => 1, 'label' => 'x']];

        self::assertIsArray($schemas);
        self::assertSame([
            'method'  => ['$ref' => '#/components/schemas/VerificationMethod'],
            'choices' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/VerificationMethod', 'enum' => ['sms']]],
            'widget'  => ['$ref' => '#/components/schemas/WidgetShape'],
            'user'    => ['$ref' => '#/components/schemas/User'],
            'owner'   => ['$ref' => '#/components/schemas/User'],
        ], $schemas['ReferencingShape']['properties']);
        self::assertSame([
            'title'              => 'Verification method',
            'description'        => 'How a user proves they own an account.',
            'type'               => 'string',
            'enum'               => ['sms', 'email'],
            'x-enumDescriptions' => ['sms' => 'A one-time code sent by **text message**.'],
        ], $schemas['VerificationMethod']);
        self::assertArrayHasKey('WidgetShape', $schemas);
        self::assertArrayHasKey('User', $schemas);

        self::assertTrue($this->validateAgainstExported($document, $pointer, ['data' => $payload])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['data' => [...$payload, 'choices' => ['email']]])->isValid());
        self::assertFalse($this->validateAgainstExported($document, $pointer, ['data' => [...$payload, 'method' => 'post']])->isValid());

        self::assertTrue(
            $this->validateDocument($document)->isValid(),
            'A document declaring a referencing shape must validate as OpenAPI 3.2: ' . $this->formatErrors($this->validateDocument($document)),
        );
        $this->assertReferencesResolve($document);
    }

    /**
     * Run the export use case against the container-resolved graph.
     *
     * @param  string|null  $audience
     * @return \SineMacula\ApiToolkit\OpenApi\ExportResult
     */
    private function export(?string $audience = null): ExportResult
    {
        /** @var \SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents $exporter */
        $exporter = $this->makeApplication()->make(ExportOpenApiComponents::class);

        return $exporter->export($audience);
    }

    /**
     * Validate a payload against the exported /users index 200 schema.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $page
     * @return \Opis\JsonSchema\ValidationResult
     */
    private function validateIndexPage(array $document, array $page): ValidationResult
    {
        return $this->validateAgainstExported($document, '/paths/~1users/get/responses/200/content/application~1json/schema', $page);
    }

    /**
     * Validate a JSON payload against the path's exported POST body schema.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $path
     * @param  string  $payload
     * @return \Opis\JsonSchema\ValidationResult
     */
    private function validateRequestBody(array $document, string $path, string $payload): ValidationResult
    {
        return $this->validateAgainstExported(
            $document,
            '/paths/' . str_replace('/', '~1', $path) . '/post/requestBody/content/application~1json/schema',
            json_decode($payload, false, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * List the query parameters the operation takes: a shared one by its
     * component name, an inline one by the query parameter it carries.
     *
     * @param  array<array-key, mixed>  $operation
     * @return array<int, string>
     */
    private function referencedParameterNames(array $operation): array
    {
        $names      = [];
        $parameters = $operation['parameters'] ?? [];

        if (!is_array($parameters)) {
            return [];
        }

        foreach ($parameters as $parameter) {

            if (!is_array($parameter) || ($parameter['in'] ?? 'query') !== 'query') {
                continue;
            }

            $name = $parameter['$ref'] ?? $parameter['name'] ?? null;

            self::assertIsString($name);

            $names[] = str_replace('#/components/parameters/', '', $name);
        }

        return $names;
    }

    /**
     * Assert that each path parameter of the operation is in the path template.
     *
     * @param  string  $template
     * @param  array<array-key, mixed>  $operation
     * @return void
     */
    private function assertPathParametersInTemplate(string $template, array $operation): void
    {
        foreach ((array) ($operation['parameters'] ?? []) as $parameter) {

            if (!is_array($parameter) || ($parameter['in'] ?? null) !== 'path') {
                continue;
            }

            self::assertIsString($parameter['name']);
            self::assertStringContainsString('{' . $parameter['name'] . '}', $template);
        }
    }

    /**
     * Register a full REST route set for the user resource.
     *
     * @return void
     */
    private function registerUserRoutes(): void
    {
        $router = $this->router();

        $router->get('users', [PathFixtureController::class, 'index']);
        $router->post('users', [PathFixtureController::class, 'store']);
        $router->get('users/{user}', [PathFixtureController::class, 'show']);
        $router->match(['PUT', 'PATCH'], 'users/{user}', [PathFixtureController::class, 'update']);
        $router->delete('users/{user}', [PathFixtureController::class, 'destroy']);
    }

    /**
     * Register one route per path parameter derivation.
     *
     * @return void
     */
    private function registerPathParameterRoutes(): void
    {
        $router = $this->router();

        $router->get('uuids/{value}', [PathBindingController::class, 'value'])->whereUuid('value');
        $router->get('numbers/{value}', [PathBindingController::class, 'value'])->whereNumber('value');
        $router->get('states/{value}', [PathBindingController::class, 'value'])->whereIn('value', ['draft', 'published']);
        $router->get('codes/{value}', [PathBindingController::class, 'value'])->whereAlpha('value');
        $router->get('ulids/{value}', [PathBindingController::class, 'value'])->whereUlid('value');
        $router->get('versions/{value}', [PathParameterExampleController::class, 'version'])->where('value', 'v[0-9]+|latest');
        $router->get('slugs/{value}', [PathBindingController::class, 'value'])->where('value', '\w+');
        $router->get('statuses/{status}', [PathBindingController::class, 'status']);
        $router->get('tickets/{ticket}', [PathBindingController::class, 'ticket']);
        $router->get('users/{user}', [PathBindingController::class, 'user']);
        $router->get('emails/{user:email}', [PathBindingController::class, 'user']);
        $router->get('numbered/{ticket}', [PathBindingController::class, 'ticket'])->whereNumber('ticket');
        $router->get('invoices/{invoice}', [PathBindingController::class, 'invoice']);
        $router->bind('blog_post', static fn (string $value): ?Post => Post::query()->find($value));
        $router->get('posts/{blog_post}', [PathBindingController::class, 'blogPost']);
    }

    /**
     * Register the read routes of a controller reading a soft-deleting model.
     *
     * @return void
     */
    private function registerSoftDeletingRoutes(): void
    {
        /** @var array<class-string, class-string> $map */
        $map = $this->getConfig()->get('api-toolkit.resources.resource_map');

        $this->getConfig()->set(
            'api-toolkit.resources.resource_map',
            [...$map, Article::class => ArticleResource::class],
        );

        SchemaCompiler::clearCache();

        $router = $this->router();

        $router->get('articles', [PathArticleController::class, 'index']);
        $router->get('articles/{article}', [PathArticleController::class, 'show']);
    }

    /**
     * Register a public organization route, a reachable leaf resource.
     *
     * @return void
     */
    private function registerOrganizationRoute(): void
    {
        $this->router()->get('organizations', [PathOrganizationController::class, 'index']);
    }

    /**
     * Register the internal-only tag route.
     *
     * @return void
     */
    private function registerTagInternalRoute(): void
    {
        $this->router()->get('tags', [PathTagInternalController::class, 'index']);
    }

    /**
     * Declare a public and an internal audience on the config repository.
     *
     * @return void
     */
    private function registerTwoAudiences(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);
    }

    /**
     * Derive a per-audience output path the way the command does.
     *
     * @param  string  $base
     * @param  string  $audience
     * @return string
     */
    private function audiencePath(string $base, string $audience): string
    {
        return substr($base, 0, -strlen('.json')) . '.' . $audience . '.json';
    }

    /**
     * Decode the paths object from a written document by path.
     *
     * @param  string  $path
     * @return array<string, mixed>
     */
    private function decodePaths(string $path): array
    {
        /** @var array{paths?: array<string, mixed>} $document */
        $document = json_decode($this->read($path), true, 512, JSON_THROW_ON_ERROR);

        return $document['paths'] ?? [];
    }

    /**
     * Read a written document by path, asserting the read succeeds.
     *
     * @param  string  $path
     * @return string
     */
    private function read(string $path): string
    {
        $contents = file_get_contents($path);

        self::assertIsString($contents);

        return $contents;
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        return $this->makeApplication()->make(Router::class);
    }

    /**
     * Register the fixture resource map on the config repository.
     *
     * @return void
     */
    private function registerResourceMap(): void
    {
        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Post::class         => PostResource::class,
            Tag::class          => TagResource::class,
        ]);
    }

    /**
     * Get the config repository instance.
     *
     * @return \Illuminate\Contracts\Config\Repository
     */
    private function getConfig(): ConfigRepository
    {
        /** @var \Illuminate\Contracts\Config\Repository */
        return $this->makeApplication()->make('config');
    }

    /**
     * Get the application instance.
     *
     * @return \Illuminate\Foundation\Application
     */
    private function makeApplication(): Application
    {
        assert($this->app !== null);

        return $this->app;
    }
}
