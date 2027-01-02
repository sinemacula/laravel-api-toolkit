<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use SineMacula\ApiToolkit\Http\Middleware\RequireIfMatch;
use SineMacula\ApiToolkit\Http\Middleware\RequireJsonBody;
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
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaNameCollisionException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ServerConfigurationException;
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
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Concerns\CreatesDocumentTables;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\Enums\DescribedCode;
use Tests\Fixtures\Enums\SelfDescribingPlan;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Models\Document;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\Alternate\SignedInShape as AlternateSignedInShape;
use Tests\Fixtures\OpenApi\Billing\InvoiceController;
use Tests\Fixtures\OpenApi\EnvelopeNamedShape;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\NumericNamedShape;
use Tests\Fixtures\OpenApi\OrganizationUserController;
use Tests\Fixtures\OpenApi\PathDocumentController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathOrganizationController;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\PathRequestBodyController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PathResponseStatusController;
use Tests\Fixtures\OpenApi\PathSchemaNameCollisionController;
use Tests\Fixtures\OpenApi\PathTaggedController;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\OpenApi\StatusNamedShape;
use Tests\Fixtures\OpenApi\UserNamedShape;
use Tests\Fixtures\OpenApi\Webhooks\EndpointTestedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\PayloadEnvelope;
use Tests\Fixtures\OpenApi\Webhooks\PaymentFailedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\WebhookEnvelope;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\AliasedStatusUserResource;
use Tests\Fixtures\Resources\CustomNamedResource;
use Tests\Fixtures\Resources\DocumentResource;
use Tests\Fixtures\Resources\EnvelopeNamedResource;
use Tests\Fixtures\Resources\ErrorNamedResource;
use Tests\Fixtures\Resources\FiltersNamedResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the OpenApiAssembler.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(OpenApiAssembler::class)]
final class OpenApiAssemblerTest extends TestCase
{
    use CreatesDocumentTables, ValidatesOpenApiDocuments, WritesDocsDirectories;

    /** @var array<class-string, class-string> The default resource map. */
    private const array RESOURCE_MAP = [
        User::class         => UserResource::class,
        Organization::class => OrganizationResource::class,
    ];

    /**
     * Point the docs directory somewhere absent so no manual leaks in.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->config()->set('api-toolkit.openapi.docs_path', sys_get_temp_dir() . '/api-toolkit-absent-' . uniqid('', true));
    }

    /**
     * Test that the assembled document declares a 3.2.x OpenAPI version.
     *
     * @return void
     */
    public function testDocumentDeclaresOpenApiThreeTwo(): void
    {
        $document = $this->assemble();

        self::assertArrayHasKey('openapi', $document);
        self::assertIsString($document['openapi']);
        self::assertStringStartsWith('3.2', $document['openapi']);
    }

    /**
     * Test that the document carries a minimal info block.
     *
     * @return void
     */
    public function testDocumentCarriesAMinimalInfoBlock(): void
    {
        $document = $this->assemble();

        self::assertIsArray($document['info']);
        self::assertArrayHasKey('title', $document['info']);
        self::assertArrayHasKey('version', $document['info']);
    }

    /**
     * Test that the info block reflects the resolved audience's info.
     *
     * @return void
     */
    public function testInfoReflectsPerAudienceConfiguration(): void
    {
        $this->config()->set('api-toolkit.openapi.default_audience', 'internal');
        $this->config()->set('api-toolkit.openapi.audiences', [
            'internal' => [
                'info' => [
                    'title'       => 'Internal API',
                    'version'     => '3.4.5',
                    'description' => 'For staff only.',
                ],
            ],
        ]);

        $info = $this->assemble()['info'];

        self::assertSame('Internal API', $info['title']);
        self::assertSame('3.4.5', $info['version']);
        self::assertSame('For staff only.', $info['description']);
    }

    /**
     * Test that the info block falls back to the top-level default.
     *
     * @return void
     */
    public function testInfoFallsBackToTopLevelDefault(): void
    {
        $this->config()->set('api-toolkit.openapi.info', [
            'title'   => 'Acme API',
            'version' => '2.0.0',
        ]);
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => []]);

        $info = $this->assemble()['info'];

        self::assertSame('Acme API', $info['title']);
        self::assertSame('2.0.0', $info['version']);
        self::assertIsArray($info);
        self::assertArrayNotHasKey('description', $info);
    }

    /**
     * Test that the manual follows the configured info description.
     *
     * @return void
     */
    public function testManualIsAppendedAfterConfiguredDescription(): void
    {
        $this->useDocsDirectory(['10-intro.md' => "# Intro\n\nWelcome."]);
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public' => ['info' => ['description' => 'Preface.']],
        ]);

        $description = $this->assemble()['info']['description'];

        self::assertSame("Preface.\n\n# Intro\n\nWelcome.", $description);
    }

    /**
     * Test that the manual is the whole description when none is configured.
     *
     * @return void
     */
    public function testManualBecomesDescriptionWhenNoneConfigured(): void
    {
        $this->useDocsDirectory(['20-body.md' => "# Body\n\nContent."]);

        $info = $this->assemble()['info'];

        self::assertSame("# Body\n\nContent.", $info['description']);
    }

    /**
     * Test that the summary is exported as configured, the manual reaching the
     * description alone.
     *
     * @return void
     */
    public function testSummaryIsExportedApartFromTheManual(): void
    {
        $this->useDocsDirectory(['10-intro.md' => "# Intro\n\nWelcome."]);
        $this->config()->set('api-toolkit.openapi.info', ['summary' => 'Orders and invoices']);

        $info = $this->assemble()['info'];

        self::assertSame('Orders and invoices', $info['summary']);
        self::assertSame("# Intro\n\nWelcome.", $info['description']);
    }

    /**
     * Test that info has no description without a configured one or docs.
     *
     * @return void
     */
    public function testDescriptionOmittedWhenManualAndConfigEmpty(): void
    {
        $this->config()->set('api-toolkit.openapi.docs_path', sys_get_temp_dir() . '/api-toolkit-absent-' . uniqid('', true));

        $info = $this->assemble()['info'];

        self::assertIsArray($info);
        self::assertArrayNotHasKey('description', $info);
    }

    /**
     * Test that the info extensions follow every standard field, the manual's
     * description included, with the audience's own replacing the shared.
     *
     * @return void
     */
    public function testInfoExtensionsFollowTheStandardFields(): void
    {
        $this->useDocsDirectory(['10-intro.md' => 'Welcome.']);
        $this->config()->set('api-toolkit.openapi.info_extensions', ['x-a' => 'shared', 'x-b' => ['url' => '/logo.png']]);
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => ['info_extensions' => ['x-a' => 'public']]]);

        self::assertSame(
            ['title' => 'API Components', 'version' => '1.0.0', 'description' => 'Welcome.', 'x-a' => 'public', 'x-b' => ['url' => '/logo.png']],
            $this->assemble()['info'],
        );
    }

    /**
     * Test that the document declares no path operations.
     *
     * @return void
     */
    public function testDocumentDeclaresNoPaths(): void
    {
        $document = $this->assembleEmptyAudience();

        self::assertArrayHasKey('paths', $document);
        self::assertSame([], (array) $document['paths']);
    }

    /**
     * Test that an empty paths value serialises to a JSON object.
     *
     * @return void
     */
    public function testPathsSerialiseToAnEmptyObject(): void
    {
        $document = $this->assembleEmptyAudience();

        self::assertSame('{}', json_encode($document['paths']));
    }

    /**
     * Test that an unconstrained request field serialises to a JSON object.
     *
     * @return void
     */
    public function testUnconstrainedSchemasSerialiseToEmptyObjects(): void
    {
        $this->router()->post('accounts', [PathRequestBodyController::class, 'restricted']);

        $properties = $this->assemble()['paths']['/accounts']['post']['requestBody']['content']['application/json']['schema']['properties'];

        self::assertSame('{}', json_encode($properties['zone']));
        self::assertSame('{"type":"array","items":{}}', json_encode($properties['labels']));
    }

    /**
     * Test that the components block is populated.
     *
     * @return void
     */
    public function testComponentsBlockIsPopulated(): void
    {
        $this->registerUserRoutes();

        $components = $this->assemble()['components'];

        self::assertIsArray($components);
        self::assertNotEmpty($components['schemas']);
        self::assertNotEmpty($components['parameters']);
        self::assertNotEmpty($components['examples']);
        self::assertArrayNotHasKey('responses', $components);
    }

    /**
     * Test that reachable resource schemas appear beside the envelope of each
     * referenced error code, and no shared error envelope.
     *
     * @return void
     */
    public function testResourceAndErrorEnvelopeSchemasArePresent(): void
    {
        $this->registerUserRoutes();

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertArrayHasKey('User', $schemas);
        self::assertArrayHasKey('Organization', $schemas);
        self::assertArrayHasKey('Error10001', $schemas);
        self::assertArrayNotHasKey('ErrorEnvelope', $schemas);
    }

    /**
     * Test that the component schemas are sorted by name whatever the order of
     * the resource map.
     *
     * @return void
     */
    public function testComponentSchemasAreSortedByNameWhateverTheResourceMapOrder(): void
    {
        $this->registerUserRoutes();

        $sorted = [
            'CursorPaginationLinks', 'CursorPaginationMeta', 'Error10001', 'Error10102', 'Error10103', 'Error10106', 'Error10108', 'Organization',
            'OrganizationFilters', 'PaginationLinks', 'PaginationMeta', 'PostFilters', 'User', 'UserFilters', 'UserStatus',
        ];

        foreach ([self::RESOURCE_MAP, array_reverse(self::RESOURCE_MAP, true)] as $resourceMap) {

            $schemas = $this->makeAssembler($resourceMap)->assemble()['components']['schemas'];

            self::assertIsArray($schemas);
            self::assertSame($sorted, array_keys($schemas));
        }
    }

    /**
     * Test that a reachable enum is emitted as its own typed component.
     *
     * @return void
     */
    public function testReferencedEnumComponentIsPresentAndReachable(): void
    {
        $this->registerUserRoutes();

        $schemas = $this->assemble()['components']['schemas'];

        self::assertSame([
            '$ref'            => '#/components/schemas/UserStatus',
            'x-query-surface' => [
                'filter' => ['key' => 'status', 'capability' => 'enum', 'operators' => ['$eq', '$neq']],
                'sort'   => ['key' => 'status', 'indexed' => true],
            ],
        ], $schemas['User']['properties']['status']);
        self::assertSame(['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']], $schemas['UserStatus']);
    }

    /**
     * Test that an enum's case descriptions keyed by numeric values export as
     * an object, in a valid document.
     *
     * @return void
     */
    public function testEnumCaseDescriptionsOfNumericValuesExportAsAnObject(): void
    {
        $this->router()->get('codes/{code}', static fn (DescribedCode $code): string => $code->value);

        $document = $this->assemble();

        self::assertStringContainsString(
            '"DescribedCode":{"title":"Described code","type":"string","enum":["0","1"],"x-enumDescriptions":{"0":"The request was refused.","1":"The request was accepted."}}',
            (string) json_encode($document['components']['schemas']),
        );

        $this->assertValidDocument($document);
    }

    /**
     * Test that the pagination envelope schemas are emitted.
     *
     * @return void
     */
    public function testEnvelopeSchemasArePresent(): void
    {
        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertArrayHasKey(EnvelopeBuilder::PAGINATION_META_SCHEMA_NAME, $schemas);
        self::assertArrayHasKey(EnvelopeBuilder::PAGINATION_LINKS_SCHEMA_NAME, $schemas);
        self::assertArrayHasKey(EnvelopeBuilder::CURSOR_PAGINATION_META_SCHEMA_NAME, $schemas);
        self::assertArrayHasKey(EnvelopeBuilder::CURSOR_PAGINATION_LINKS_SCHEMA_NAME, $schemas);
    }

    /**
     * Test that an index offers both pagination envelopes, both retained.
     *
     * @return void
     */
    public function testIndexOffersBothPaginationShapesAndKeepsCursorSchemas(): void
    {
        $this->registerUserRoutes();

        $document = $this->assemble();
        $schema   = $document['paths']['/users']['get']['responses']['200']['content']['application/json']['schema'];
        $envelope = new EnvelopeBuilder;

        self::assertSame(
            [
                'anyOf' => [
                    $envelope->collectionEnvelope('#/components/schemas/User'),
                    $envelope->cursorCollectionEnvelope('#/components/schemas/User'),
                ],
            ],
            $schema,
        );

        $schemas = $document['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertArrayHasKey(EnvelopeBuilder::CURSOR_PAGINATION_META_SCHEMA_NAME, $schemas);
        self::assertArrayHasKey(EnvelopeBuilder::CURSOR_PAGINATION_LINKS_SCHEMA_NAME, $schemas);
    }

    /**
     * Test that securitySchemes carries exactly the referenced schemes.
     *
     * @return void
     */
    public function testSecuritySchemesReflectReferencedSchemes(): void
    {
        $this->configureGuards();

        $router = $this->router();
        $router->get('users', [PathFixtureController::class, 'index'])->middleware('auth:api');
        $router->get('admins', [PathFixtureController::class, 'index'])->middleware('auth:admin');
        $router->get('sessions', [PathFixtureController::class, 'index'])->middleware('auth:web');

        $schemes = $this->assemble()['components']['securitySchemes'];

        self::assertIsArray($schemes);
        self::assertSame(['bearerAuth', 'basicAuth', 'cookieAuth'], array_keys($schemes));
        self::assertSame(['type' => 'http', 'scheme' => 'bearer'], $schemes['bearerAuth']);
        self::assertSame(['type' => 'http', 'scheme' => 'basic'], $schemes['basicAuth']);
        self::assertSame('apiKey', $schemes['cookieAuth']['type']);
        self::assertSame('cookie', $schemes['cookieAuth']['in']);
    }

    /**
     * Test that securitySchemes is omitted when no path references a scheme.
     *
     * @return void
     */
    public function testSecuritySchemesOmittedWhenNoRouteIsAuthenticated(): void
    {
        $this->registerUserRoutes();

        $components = $this->assemble()['components'];

        self::assertIsArray($components);
        self::assertArrayNotHasKey('securitySchemes', $components);
    }

    /**
     * Test that the total-count and entity-tag headers are emitted under
     * components.headers.
     *
     * @return void
     */
    public function testSharedResponseHeadersArePresent(): void
    {
        $headers = $this->assemble()['components']['headers'];

        self::assertIsArray($headers);
        self::assertSame([EnvelopeBuilder::TOTAL_COUNT_HEADER_NAME, EnvelopeBuilder::ETAG_HEADER_NAME], array_keys($headers));
    }

    /**
     * Test that a document of conditional writes over a versioned resource is a
     * valid OpenAPI document whose precondition errors resolve.
     *
     * @return void
     */
    public function testConditionalWritesExportAValidDocument(): void
    {
        $router = $this->router();

        $router->get('documents/{document}', [PathDocumentController::class, 'show'])->middleware(RequireIfMatch::class);
        $router->match(['PUT', 'PATCH'], 'documents/{document}', [PathDocumentController::class, 'update'])->middleware(RequireIfMatch::class);

        $document  = $this->makeAssembler([Document::class => DocumentResource::class, Tag::class => TagResource::class])->assemble();
        $responses = $document['paths']['/documents/{document}']['patch']['responses'] ?? null;
        $examples  = $document['components']['examples']                               ?? null;

        self::assertIsArray($responses);
        self::assertIsArray($examples);
        self::assertSame([200, 403, 404, 412, 422, 428, 500], array_keys($responses));
        self::assertArrayHasKey('Error10114', $examples);
        self::assertArrayHasKey('Error10115', $examples);

        $this->assertValidDocument($document);
    }

    /**
     * Test that a document of writes requiring a JSON body is a valid OpenAPI
     * document whose body refusals resolve.
     *
     * @return void
     */
    public function testJsonBodyWritesExportAValidDocument(): void
    {
        $this->router()->match(['PUT', 'PATCH'], 'documents/{document}', [PathRequestBodyController::class, 'update'])->middleware(RequireJsonBody::class);

        $document  = $this->makeAssembler([Document::class => DocumentResource::class, Tag::class => TagResource::class])->assemble();
        $responses = $document['paths']['/documents/{document}']['put']['responses'] ?? null;
        $examples  = $document['components']['examples']                             ?? null;

        self::assertIsArray($responses);
        self::assertIsArray($examples);
        self::assertSame([200, 400, 404, 415, 422, 500], array_keys($responses));
        self::assertArrayHasKey('Error10100', $examples);
        self::assertArrayHasKey('Error10116', $examples);

        $this->assertValidDocument($document);
    }

    /**
     * Test that a document of writes accepting an Idempotency-Key is a valid
     * OpenAPI document whose idempotency errors resolve.
     *
     * @return void
     */
    public function testIdempotentWritesExportAValidDocument(): void
    {
        $router = $this->router();

        $router->post('documents', [PathDocumentController::class, 'store'])->middleware(HandleIdempotencyKey::class . ':' . HandleIdempotencyKey::REQUIRED);
        $router->patch('documents/{document}', [PathDocumentController::class, 'update'])->middleware(HandleIdempotencyKey::class);

        $document = $this->makeAssembler([Document::class => DocumentResource::class, Tag::class => TagResource::class])->assemble();
        $create   = $document['paths']['/documents']['post']['responses']             ?? null;
        $update   = $document['paths']['/documents/{document}']['patch']['responses'] ?? null;
        $examples = $document['components']['examples']                               ?? null;

        self::assertIsArray($create);
        self::assertIsArray($update);
        self::assertIsArray($examples);
        self::assertSame([201, 400, 403, 409, 422, 500, 503], array_keys($create));
        self::assertSame([200, 400, 403, 404, 409, 412, 422, 500, 503], array_keys($update));

        foreach (['Error10117', 'Error10118', 'Error10119', 'Error10120'] as $example) {
            self::assertArrayHasKey($example, $examples);
        }

        $this->assertValidDocument($document);
    }

    /**
     * Test that the shared query parameters are emitted once, without the
     * filters and order each index states for its own resource.
     *
     * @return void
     */
    public function testSharedParametersAreEmittedOnce(): void
    {
        $parameters = $this->assemble()['components']['parameters'];

        self::assertIsArray($parameters);
        self::assertArrayHasKey('Fields', $parameters);
        self::assertArrayHasKey('Trashed', $parameters);
        self::assertArrayNotHasKey('Filters', $parameters);
        self::assertArrayNotHasKey('Order', $parameters);
    }

    /**
     * Test that the filter document of an index's resource is emitted with
     * those of the resources its relations reach, and no other.
     *
     * @return void
     */
    public function testFilterDocumentsReachableFromAnIndexAreEmitted(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame(['OrganizationFilters', 'PostFilters', 'UserFilters'], $this->filterDocumentsIn($schemas));
    }

    /**
     * Test that the built document maps each operation serving a resource to
     * its model's qualified key column, and is the document assembled.
     *
     * @return void
     */
    public function testBuildMapsEachResourceOperationToItsModelsKeyColumn(): void
    {
        $this->router()->get('ping', static fn (): null => null);
        $this->router()->get('users', [PathFixtureController::class, 'index']);
        $this->router()->delete('users/{user}', [PathFixtureController::class, 'destroy']);

        $assembler = $this->makeAssembler();
        $built     = $assembler->build();

        self::assertSame(['/users' => ['get' => 'users.id'], '/users/{user}' => ['delete' => 'users.id']], $built->cursorColumns);
        self::assertEquals($built->document, $assembler->assemble());
    }

    /**
     * Test that an operation's key column is the one of the route the paths
     * keep for it, with or without a model: a form omitting optional parameters
     * never replaces an earlier route, a later full route does.
     *
     * @return void
     */
    public function testKeyColumnIsTheOneOfTheRouteThePathsKeep(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index']);
        $this->router()->get('users/{organization?}', [PathOrganizationController::class, 'index']);
        $this->router()->get('members/{organization?}', [PathOrganizationController::class, 'index']);
        $this->router()->get('members', [PathFixtureController::class, 'index']);
        $this->router()->get('lists', [PathResponseSchemaController::class, 'list']);
        $this->router()->get('lists/{organization?}', [PathOrganizationController::class, 'index']);
        $this->router()->get('teams/{organization?}', [PathOrganizationController::class, 'index']);
        $this->router()->get('teams', [PathResponseSchemaController::class, 'list']);

        self::assertSame([
            '/users'                  => ['get' => 'users.id'],
            '/users/{organization}'   => ['get' => 'organizations.id'],
            '/members'                => ['get' => 'users.id'],
            '/members/{organization}' => ['get' => 'organizations.id'],
            '/lists'                  => ['get' => 'users.id'],
            '/lists/{organization}'   => ['get' => 'organizations.id'],
            '/teams'                  => ['get' => 'users.id'],
            '/teams/{organization}'   => ['get' => 'organizations.id'],
        ], $this->makeAssembler()->build()->cursorColumns);
    }

    /**
     * Test that a nested index's key column is the one of the model it lists,
     * not of the parent it authorizes.
     *
     * @return void
     */
    public function testKeyColumnOfANestedIndexIsTheListedModels(): void
    {
        $this->router()->get('organizations/{organization}/users', [OrganizationUserController::class, 'index']);

        self::assertSame(['/organizations/{organization}/users' => ['get' => 'users.id']], $this->makeAssembler()->build()->cursorColumns);
    }

    /**
     * Test that a document whose paths take no filters emits no filter
     * document.
     *
     * @return void
     */
    public function testNoFilterDocumentIsEmittedWithoutAnIndex(): void
    {
        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame([], $this->filterDocumentsIn($schemas));
    }

    /**
     * Test that an enum only a filter value references is emitted.
     *
     * @return void
     */
    public function testAnEnumOnlyAFilterValueReferencesIsEmitted(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index']);

        $schemas = $this->makeAssembler([User::class => AliasedStatusUserResource::class])->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertStringNotContainsString('UserStatus', (string) json_encode($schemas['AliasedStatusUser']));
        self::assertSame(['$ref' => '#/components/schemas/UserStatus'], $schemas['AliasedStatusUserFilters']['properties']['status']['anyOf'][0]);
        self::assertSame(['title' => 'User status', 'type' => 'string', 'enum' => ['active', 'inactive', 'banned']], $schemas['UserStatus']);
    }

    /**
     * Test that a resource named like another's filter document fails the
     * export, naming both.
     *
     * @return void
     */
    public function testResourceNamedLikeAFilterDocumentFailsTheExport(): void
    {
        $this->expectCollision('UserFilters', FiltersNamedResource::class, UserResource::class);

        $this->makeAssembler([...self::RESOURCE_MAP, Document::class => FiltersNamedResource::class])->assemble();
    }

    /**
     * Test that the error examples are pruned to those the paths reference.
     *
     * @return void
     */
    public function testErrorExamplesArePrunedToThoseReferenced(): void
    {
        $this->registerUserRoutes();

        $examples = $this->assemble()['components']['examples'];

        self::assertIsArray($examples);
        self::assertSame(['Error10001', 'Error10102', 'Error10103', 'Error10106', 'Error10108'], array_keys($examples));
        self::assertSame(
            ['summary' => 'Not Found', 'value' => ['error' => ['status' => 404, 'code' => 10103, 'title' => 'Not Found', 'detail' => 'The requested resource could not be found']]],
            $examples['Error10103'],
        );
    }

    /**
     * Test that a document without paths carries no error example.
     *
     * @return void
     */
    public function testDocumentWithoutPathsCarriesNoErrorExample(): void
    {
        $components = $this->assemble()['components'];

        self::assertIsArray($components);
        self::assertArrayNotHasKey('examples', $components);
        self::assertArrayNotHasKey('responses', $components);
    }

    /**
     * Test that the document lists, last, each error code its operations
     * document and each a request can get before it reaches one, while its
     * components hold the envelopes and examples of the documented codes only.
     *
     * @return void
     */
    public function testErrorCodesAreThoseTheOperationsDocumentAndTheGlobalOnes(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->registerUserRoutes();

        $document   = $this->assemble();
        $codes      = $document['x-error-codes'];
        $components = $document['components'];

        self::assertIsArray($codes);
        self::assertIsArray($components);
        self::assertIsArray($components['schemas']);
        self::assertIsArray($components['examples']);
        self::assertSame('x-error-codes', array_key_last($document));
        self::assertSame([10001, 10102, 10103, 10104, 10106, 10108, 10200], array_column($codes, 'code'));
        self::assertSame(['Error10001', 'Error10102', 'Error10103', 'Error10106', 'Error10108'], array_values(preg_grep('/^Error\d+$/', array_keys($components['schemas'])) ?: []));
        self::assertSame(['Error10001', 'Error10102', 'Error10103', 'Error10106', 'Error10108'], array_keys($components['examples']));
        self::assertArrayNotHasKey('responses', $components);
        self::assertSame(
            ['code' => 10104, 'name' => 'Method Not Allowed', 'description' => 'This request is not permitted', 'status' => 405],
            $codes[3],
        );
    }

    /**
     * Test that by default neither an unversioned nor a versioned document
     * lists error codes, even one a hook writes.
     *
     * @return void
     */
    public function testErrorCodesAreLeftOutByDefault(): void
    {
        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->replace(['x-error-codes' => [['code' => 1]], ...$document->toArray()]);
        });

        $this->registerUserRoutes();

        $assembler = $this->makeAssembler();

        self::assertArrayNotHasKey('x-error-codes', $assembler->assemble());
        self::assertArrayNotHasKey('x-error-codes', $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01')));
    }

    /**
     * Test that a document without operations carries no error codes.
     *
     * @return void
     */
    public function testDocumentWithoutOperationsCarriesNoErrorCodes(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        self::assertArrayNotHasKey('x-error-codes', $this->assembleEmptyAudience());
    }

    /**
     * Test that a code only another audience's operation documents is left out
     * of the audience's error codes.
     *
     * @return void
     */
    public function testErrorCodesLeaveOutThoseOnlyAnotherAudienceDocuments(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $this->router()->get('users', [PathFixtureController::class, 'index']);
        $this->router()->post('users', [PathFixtureController::class, 'store'])->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $assembler = $this->makeAssembler();
        $public    = $assembler->assemble('public')['x-error-codes'];
        $internal  = $assembler->assemble('internal')['x-error-codes'];

        self::assertIsArray($public);
        self::assertIsArray($internal);
        self::assertNotContains(10108, array_column($public, 'code'));
        self::assertContains(10108, array_column($internal, 'code'));
    }

    /**
     * Test that a versioned document's error codes are read once its change
     * hooks and negotiation have run, so they hold the refusals the version
     * documents and not a code whose only response a hook removed.
     *
     * @return void
     */
    public function testVersionedErrorCodesFollowTheHooksAndNegotiation(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('users.index', static function (array $operation): array {
                unset($operation['responses'][422]);

                return $operation;
            });
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');

        $assembler = $this->makeAssembler();
        $version   = VersioningSettings::registry()->get('2026-01-01');
        $refusals  = [10202, 10203, 10204];
        $codes     = static fn (array $document): array => array_column(is_array($document['x-error-codes']) ? $document['x-error-codes'] : [], 'code');

        $refused = $codes($assembler->assemble('public', $version));

        self::assertSame($refusals, array_values(array_intersect($refused, $refusals)));
        self::assertNotContains(10106, $refused);
        self::assertContains(10106, $codes($assembler->assemble('public')));

        $this->config()->set('api-toolkit.versioning.fallback', '2026-01-01');

        self::assertSame([10203, 10204], array_values(array_intersect($codes($assembler->assemble('public', $version)), $refusals)));
    }

    /**
     * Test that error codes a hook writes are replaced by those the document's
     * operations document, listed last.
     *
     * @return void
     */
    public function testHookWrittenErrorCodesAreReplaced(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->replace(['x-error-codes' => [['code' => 1]], ...$document->toArray()]);
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $assembler = $this->makeAssembler();
        $document  = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));

        self::assertSame('x-error-codes', array_key_last($document));
        self::assertSame($assembler->assemble('public')['x-error-codes'], $document['x-error-codes']);
    }

    /**
     * Test that the codes a request can get before it reaches an operation
     * outlive a hook removing every error response of a versioned document.
     *
     * @return void
     */
    public function testGlobalErrorCodesOutliveAHookRemovingEveryErrorResponse(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('users.index', static fn (array $operation): array => [...$operation, 'responses' => [200 => ['description' => 'OK.']]]);
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $codes = $this->makeAssembler()->assemble('public', VersioningSettings::registry()->get('2026-01-01'))['x-error-codes'];

        self::assertIsArray($codes);
        self::assertSame([10103, 10104, 10200], array_column($codes, 'code'));
    }

    /**
     * Test that a hook removing every path leaves no error code, global ones
     * included.
     *
     * @return void
     */
    public function testHookRemovingEveryPathLeavesNoErrorCode(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->replace([...$document->toArray(), 'paths' => []]);
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        self::assertArrayNotHasKey('x-error-codes', $this->makeAssembler()->assemble('public', VersioningSettings::registry()->get('2026-01-01')));
    }

    /**
     * Test that a versioned document whose operations negotiate no version
     * lists no negotiation refusal.
     *
     * @return void
     */
    public function testVersionedErrorCodesWithoutNegotiationHoldNoRefusal(): void
    {
        $this->config()->set('api-toolkit.openapi.error_codes', true);

        $this->publishVersions(static function (): void {});

        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $codes = $this->makeAssembler()->assemble('public', VersioningSettings::registry()->get('2026-01-01'))['x-error-codes'];

        self::assertIsArray($codes);
        self::assertSame([], array_intersect(array_column($codes, 'code'), [10202, 10203, 10204]));
    }

    /**
     * Test that a document fitted to a version leaves out the operations it no
     * longer serves, runs every newer change's document hook and then documents
     * the version, while an unversioned document does neither.
     *
     * @return void
     */
    public function testVersionedDocumentIsFittedToItsVersion(): void
    {
        $this->config()->set('api-toolkit.openapi.api_versions', true);

        $hooked = null;

        $this->publishVersions(static function (VersionedDocument $document) use (&$hooked): void {
            $document->operation('users.index', static fn (array $operation): array => [...$operation, 'deprecated' => true]);

            $hooked = $document->toArray();
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');
        $this->router()->get('reports/legacy', [PathFixtureController::class, 'export'])->middleware('api')->name('reports.legacy');

        $assembler = $this->makeAssembler();
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));
        $current   = $assembler->assemble('public');
        $versioned = $newer['paths']['/users']['get']['parameters'];
        $plain     = $current['paths']['/users']['get']['parameters'];

        self::assertIsArray($versioned);
        self::assertIsArray($plain);
        self::assertSame(['/users', '/reports/legacy'], array_keys((array) $older['paths']));
        self::assertSame(['/users'], array_keys((array) $newer['paths']));
        self::assertTrue($older['paths']['/users']['get']['deprecated']);
        self::assertNull($newer['paths']['/users']['get']['deprecated'] ?? null);
        self::assertSame(['2026-01-01', '2027-01-01'], [$older['info']['version'], $newer['info']['version']]);
        self::assertArrayHasKey('x-api-versions', $older);
        self::assertArrayHasKey('x-api-versions', $newer);
        self::assertContains('Api-Version', array_column($versioned, 'name'));
        self::assertSame(['/users', '/reports/legacy'], array_keys((array) $current['paths']));
        self::assertArrayNotHasKey('x-api-versions', $current);
        self::assertNotContains('Api-Version', array_column($plain, 'name'));
        self::assertIsArray($hooked);
        self::assertSame($current['info'], $hooked['info']);
        self::assertArrayNotHasKey('x-api-versions', $hooked);
        self::assertSame($plain, $hooked['paths']['/users']['get']['parameters']);
        self::assertFalse(isset($hooked['paths']['/users']['get']['responses'][400]));
    }

    /**
     * Test that a versioned document lists only the tags and tag groups its
     * operations use, once its change hooks have run, so an operation the
     * version no longer serves leaves none of its own behind, and a remaining
     * group keeps its description.
     *
     * @return void
     */
    public function testVersionedTagsAreThoseItsOperationsUse(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_groups', ['Everything' => ['Reports', 'User']]);
        $this->useDocsDirectory(['tag-groups/Everything.md' => 'All of it.']);

        $this->publishVersions(static function (): void {});

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');
        $this->router()->get('reports/legacy', [PathTaggedController::class, 'report'])->middleware('api')->name('reports.legacy');

        $assembler = $this->makeAssembler();
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));

        self::assertSame(
            [
                ['name' => 'Everything', 'kind' => 'nav', 'description' => 'All of it.'],
                ['name' => 'Reports', 'parent' => 'Everything'],
                ['name' => 'User', 'parent' => 'Everything'],
            ],
            $older['tags'],
        );
        self::assertSame([['name' => 'Everything', 'description' => 'All of it.', 'tags' => ['Reports', 'User']]], $older['x-tagGroups']);
        self::assertSame([['name' => 'Everything', 'kind' => 'nav', 'description' => 'All of it.'], ['name' => 'User', 'parent' => 'Everything']], $newer['tags']);
        self::assertSame([['name' => 'Everything', 'description' => 'All of it.', 'tags' => ['User']]], $newer['x-tagGroups']);

        $this->config()->set('api-toolkit.openapi.tag_groups', ['Reporting' => ['Reports'], 'Accounts' => ['User']]);
        $this->useDocsDirectory(['tag-groups/Reporting.md' => 'Reports.', 'tag-groups/Accounts.md' => 'Users.']);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('reports.legacy', static fn (array $entry): array => array_diff_key($entry, ['tags' => true]));
        });

        $retagged = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));

        self::assertSame([['name' => 'Accounts', 'kind' => 'nav', 'description' => 'Users.'], ['name' => 'User', 'parent' => 'Accounts']], $retagged['tags']);
        self::assertSame([['name' => 'Accounts', 'description' => 'Users.', 'tags' => ['User']]], $retagged['x-tagGroups']);

        $this->publishVersions(static function (VersionedDocument $document): void {
            foreach (['users.index', 'reports.legacy'] as $operation) {
                $document->operation($operation, static fn (array $entry): array => array_diff_key($entry, ['tags' => true]));
            }
        });

        $untagged = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));

        self::assertSame(['openapi', 'info', 'paths', 'components'], array_keys($untagged));
    }

    /**
     * Test that a tag a version's change adds to the tags list keeps its object
     * beside the nested groups.
     *
     * @return void
     */
    public function testVersionedTagAChangeAddsKeepsItsObject(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_groups', ['Accounts' => ['User']]);

        $this->publishVersions(static function (VersionedDocument $document): void {

            $document->operation('reports.legacy', static fn (array $entry): array => ['tags' => ['Legacy']] + $entry);

            $replaced           = $document->toArray();
            $replaced['tags'][] = ['name' => 'Legacy', 'description' => 'Old reports.'];

            $document->replace($replaced);
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');
        $this->router()->get('reports/legacy', [PathTaggedController::class, 'report'])->middleware('api')->name('reports.legacy');

        $older = $this->makeAssembler()->assemble('public', VersioningSettings::registry()->get('2026-01-01'));

        self::assertSame(
            [['name' => 'Accounts', 'kind' => 'nav'], ['name' => 'User', 'parent' => 'Accounts'], ['name' => 'Legacy', 'description' => 'Old reports.']],
            $older['tags'],
        );
        self::assertValidDocument($older);
    }

    /**
     * Test that a group named like a tag it lists stays the parent of its other
     * tags once a version drops that tag, as a navigation tag carrying the
     * group's description.
     *
     * @return void
     */
    public function testVersionedGroupOutlivingItsNamesakeTagBecomesANavigationTag(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_groups', ['Reports' => ['Reports', 'User']]);
        $this->useDocsDirectory(['tags/Reports.md' => 'Legacy reports.', 'tag-groups/Reports.md' => 'Reporting.']);

        $this->publishVersions(static function (): void {});

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');
        $this->router()->get('reports/legacy', [PathTaggedController::class, 'report'])->middleware('api')->name('reports.legacy');

        $assembler = $this->makeAssembler();
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));

        self::assertSame([['name' => 'Reports', 'description' => 'Legacy reports.'], ['name' => 'User', 'parent' => 'Reports']], $older['tags']);
        self::assertSame([['name' => 'Reports', 'kind' => 'nav', 'description' => 'Reporting.'], ['name' => 'User', 'parent' => 'Reports']], $newer['tags']);
        self::assertValidDocument($older);
        self::assertValidDocument($newer);
    }

    /**
     * Test that the schemas of a versioned document are pruned once the change
     * hooks have run, so a hook may reference a schema the current contract no
     * longer does, and one it no longer references is left out.
     *
     * @return void
     */
    public function testVersionedSchemasArePrunedAfterTheChangeHooks(): void
    {
        $this->useDocsDirectory(['schemas/Tag.md' => 'Labels.']);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('users.index', static function (array $operation): array {
                $operation['responses'][200]['content']['application/json']['schema'] = ['$ref' => '#/components/schemas/Tag'];

                return $operation;
            });
        });

        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');

        $assembler = $this->makeAssembler([...self::RESOURCE_MAP, Tag::class => TagResource::class]);
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));
        $current   = $assembler->assemble('public');

        self::assertSame('Labels.', $older['components']['schemas']['Tag']['description']);
        self::assertFalse(isset($newer['components']['schemas']['Tag']));
        self::assertFalse(isset($current['components']['schemas']['Tag']));
        self::assertFalse(isset($older['components']['schemas']['User']));
        self::assertTrue(isset($newer['components']['schemas']['User']));
    }

    /**
     * Test that the assembled document serialises to valid JSON.
     *
     * @return void
     */
    public function testDocumentSerialisesToJson(): void
    {
        $json = json_encode($this->assemble(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        self::assertIsString($json);
        self::assertStringContainsString('"openapi"', $json);
    }

    /**
     * Test that a non-empty audience argument is honoured verbatim.
     *
     * @return void
     */
    public function testExplicitAudienceIsHonouredOverDefault(): void
    {
        $this->config()->set('api-toolkit.openapi.default_audience', 'public');
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public'   => ['info' => ['title' => 'Public API', 'version' => '1.0.0']],
            'internal' => ['info' => ['title' => 'Internal API', 'version' => '9.9.9']],
        ]);

        $info = $this->makeAssembler()->assemble('internal')['info'];

        self::assertSame('Internal API', $info['title']);
        self::assertSame('9.9.9', $info['version']);
    }

    /**
     * Test that two security requirements contribute both schemes.
     *
     * @return void
     */
    public function testSecuritySchemesAccumulateAcrossRequirements(): void
    {
        $this->configureGuards();

        $this->router()->get('reports', [PathFixtureController::class, 'index'])->middleware('auth:api,web');

        $schemes = $this->assemble()['components']['securitySchemes'];

        self::assertIsArray($schemes);
        self::assertArrayHasKey('bearerAuth', $schemes);
        self::assertArrayHasKey('cookieAuth', $schemes);
    }

    /**
     * Test that a configured scheme with a numeric name is defined under that
     * name, although PHP keys the requirement naming it by integer.
     *
     * @return void
     */
    public function testNumericSchemeNameIsDefined(): void
    {
        $this->config()->set('auth.guards.partner', ['driver' => 'partner']);
        $this->config()->set('api-toolkit.openapi.security.drivers', [
            'partner' => ['name' => '2024', 'definition' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Partner']],
        ]);

        $this->router()->get('reports', [PathFixtureController::class, 'index'])->middleware('auth:partner');

        $schemes = $this->assemble()['components']['securitySchemes'];

        self::assertSame(['2024' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Partner']], $schemes);
    }

    /**
     * Test that a document without paths carries no error envelope.
     *
     * @return void
     */
    public function testDocumentWithoutPathsCarriesNoErrorEnvelope(): void
    {
        $schemas = $this->assembleEmptyAudience()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame([], preg_grep('/^Error/', array_map(strval(...), array_keys($schemas))));
    }

    /**
     * Test that a resource named like an error envelope collides only once a
     * path references its code.
     *
     * @return void
     */
    public function testResourceNamedLikeAnErrorEnvelopeCollidesOnceItsCodeIsReferenced(): void
    {
        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $this->makeAssembler([Organization::class => ErrorNamedResource::class])->assemble();

        $this->router()->post('users', [PathRequestBodyController::class, 'formRequest']);

        $this->expectCollision('Error10106', ErrorNamedResource::class, ErrorResponseBuilder::class);

        $this->makeAssembler([Organization::class => ErrorNamedResource::class])->assemble();
    }

    /**
     * Test that configured servers are exported in order, intact.
     *
     * @return void
     */
    public function testConfiguredServersAreExportedInOrder(): void
    {
        $servers = [
            ['url' => 'https://api.example.com', 'description' => 'Production'],
            [
                'url'         => 'https://{region}.api.example.com',
                'description' => 'Regional',
                'variables'   => ['region' => ['default' => 'eu', 'enum' => ['eu', 'us']]],
            ],
        ];

        $this->config()->set('api-toolkit.openapi.servers', $servers);

        $document = $this->assemble();

        self::assertSame($servers, $document['servers']);
        self::assertSame(['openapi', 'info', 'servers', 'paths', 'components'], array_keys($document));
    }

    /**
     * Test that an audience's own servers replace the global list.
     *
     * @return void
     */
    public function testAudienceServersReplaceTheGlobalListForThatAudienceOnly(): void
    {
        $global  = [['url' => 'https://api.example.com'], ['url' => 'https://internal.example.com']];
        $partner = [['url' => 'https://partners.example.com', 'description' => 'Partners']];

        $this->config()->set('api-toolkit.openapi.servers', $global);
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public'  => [],
            'partner' => ['servers' => $partner],
        ]);

        $assembler = $this->makeAssembler();

        self::assertSame($partner, $assembler->assemble('partner')['servers']);
        self::assertSame($global, $assembler->assemble('public')['servers']);
    }

    /**
     * Test that a domain route's servers are built from its audience's own
     * servers, which replace the global list.
     *
     * @return void
     */
    public function testDomainRouteServersFollowTheAudiencesServers(): void
    {
        RouteFacade::domain('{account}.example.com')->get('projects', [PathFixtureController::class, 'index']);

        $this->config()->set('api-toolkit.openapi.servers', [['url' => 'https://api.example.com/v1']]);
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public'  => [],
            'partner' => ['servers' => [['url' => 'https://partners.example.com/v2']]],
        ]);

        $assembler = $this->makeAssembler();
        $variables = ['account' => ['default' => 'account']];

        self::assertSame([['url' => 'https://{account}.example.com/v2', 'variables' => $variables]], $assembler->assemble('partner')['paths']['/projects']['get']['servers']);
        self::assertSame([['url' => 'https://{account}.example.com/v1', 'variables' => $variables]], $assembler->assemble('public')['paths']['/projects']['get']['servers']);
    }

    /**
     * Test that no servers key is exported when the list is empty.
     *
     * @return void
     */
    public function testNoServersKeyWithoutConfiguredServers(): void
    {
        self::assertArrayNotHasKey('servers', $this->assemble());

        $this->config()->set('api-toolkit.openapi.servers', [['url' => 'https://api.example.com']]);
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => ['servers' => []]]);

        self::assertArrayNotHasKey('servers', $this->makeAssembler()->assemble('public'));
    }

    /**
     * Test that a server without a string url fails the export.
     *
     * @return void
     */
    public function testServerWithoutAStringUrlFailsTheExport(): void
    {
        $this->config()->set('api-toolkit.openapi.servers', [['description' => 'Production']]);

        $this->expectException(ServerConfigurationException::class);
        $this->expectExceptionMessage('Unable to export the global OpenAPI servers: server [0] must declare a non-empty string url.');

        $this->assemble();
    }

    /**
     * Test that a resource named like an envelope schema fails the export.
     *
     * @return void
     */
    public function testResourceNamedLikeASharedEnvelopeFailsTheExport(): void
    {
        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "PaginationMeta" is derived by both [%s] and [%s].'
                . ' Disambiguate one with the #[SchemaName] attribute.',
            EnvelopeNamedResource::class,
            EnvelopeBuilder::class,
        ));

        $this->makeAssembler([Organization::class => EnvelopeNamedResource::class])->assemble();
    }

    /**
     * Test that a declared single shape is exported as one titled component.
     *
     * @return void
     */
    public function testDeclaredShapeIsExportedAsATitledComponent(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame(['title' => 'Widget Shape', ...WidgetShape::schema()], $schemas['WidgetShape']);
    }

    /**
     * Test that every member of a declared union is exported as a titled
     * component.
     *
     * @return void
     */
    public function testDeclaredUnionMembersAreExportedAsTitledComponents(): void
    {
        $this->router()->get('session', [PathResponseSchemaController::class, 'named']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame(['title' => 'Signed In Shape', ...SignedInShape::schema()], $schemas['SignedInShape']);
        self::assertSame(['title' => 'Mfa Challenge', ...MfaChallengeShape::schema()], $schemas['MfaChallenge']);
    }

    /**
     * Test that a shape declared by two operations references one component.
     *
     * @return void
     */
    public function testShapeDeclaredTwiceReferencesOneComponent(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);
        $this->router()->post('jobs', [PathResponseStatusController::class, 'queue']);

        $document  = $this->assemble();
        $reference = ['$ref' => '#/components/schemas/WidgetShape'];

        self::assertSame($reference, $document['paths']['/widget']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']);
        self::assertSame($reference, $document['paths']['/jobs']['post']['responses']['202']['content']['application/json']['schema']['properties']['data']);
        self::assertSame(['title' => 'Widget Shape', ...WidgetShape::schema()], $document['components']['schemas']['WidgetShape']);
    }

    /**
     * Test that a shape with a numeric component name keeps the component its
     * reference resolves to.
     *
     * @return void
     */
    public function testNumericallyNamedShapeKeepsItsComponent(): void
    {
        $this->router()->get('numeric', [PathResponseSchemaController::class, 'numeric']);

        $document = $this->assemble();
        $response = $document['paths']['/numeric']['get']['responses']['200'];

        self::assertSame(['$ref' => '#/components/schemas/123'], $response['content']['application/json']['schema']['properties']['data']);
        self::assertSame(['title' => '123', ...NumericNamedShape::schema()], $document['components']['schemas']['123']);
    }

    /**
     * Test that a shape named like a resource fails the export.
     *
     * @return void
     */
    public function testShapeNamedLikeAResourceFailsTheExport(): void
    {
        $this->router()->get('user', [PathSchemaNameCollisionController::class, 'user']);

        $this->expectCollision('User', UserResource::class, UserNamedShape::class);

        $this->assemble();
    }

    /**
     * Test that a shape named like a shared envelope fails the export.
     *
     * @return void
     */
    public function testShapeNamedLikeASharedEnvelopeFailsTheExport(): void
    {
        $this->router()->get('envelope', [PathSchemaNameCollisionController::class, 'envelope']);

        $this->expectCollision('PaginationMeta', EnvelopeBuilder::class, EnvelopeNamedShape::class);

        $this->assemble();
    }

    /**
     * Test that two shapes sharing a short name fail the export.
     *
     * @return void
     */
    public function testShapesSharingAShortNameFailTheExport(): void
    {
        $this->router()->get('session', [PathResponseSchemaController::class, 'union']);
        $this->router()->get('alternate', [PathSchemaNameCollisionController::class, 'alternate']);

        $this->expectCollision('SignedInShape', SignedInShape::class, AlternateSignedInShape::class);

        $this->assemble();
    }

    /**
     * Test that an enum named like a shape fails the export.
     *
     * @return void
     */
    public function testEnumNamedLikeAShapeFailsTheExport(): void
    {
        $this->router()->get('status', [PathSchemaNameCollisionController::class, 'status']);

        $this->expectCollision('UserStatus', StatusNamedShape::class, UserStatus::class);

        $this->assemble();
    }

    /**
     * Test that an enum shape no enum reference claims is exported as a
     * component.
     *
     * @return void
     */
    public function testEnumShapeIsExportedAsATitledComponent(): void
    {
        $this->router()->get('plan', [PathResponseSchemaController::class, 'enum']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame(['title' => 'Self Describing Plan', ...SelfDescribingPlan::schema()], $schemas['SelfDescribingPlan']);
    }

    /**
     * Test that an enum named as a shape and referenced as an enum fails the
     * export.
     *
     * @return void
     */
    public function testEnumShapeReferencedAsAnEnumFailsTheExport(): void
    {
        $this->router()->post('plan', [PathSchemaNameCollisionController::class, 'plan']);

        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "SelfDescribingPlan" is derived by [%s] both as an enum and as a'
                . ' #[ResponseSchema] shape. Declare the response shape on a class that is not an enum.',
            SelfDescribingPlan::class,
        ));

        $this->assemble();
    }

    /**
     * Test that the shapes one audience names are not claimed in the next.
     *
     * @return void
     */
    public function testShapesClaimedByOneAudienceDoNotCollideInAnother(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => ['posture' => 'allowlist'],
        ]);
        $this->router()->get('session', [PathResponseSchemaController::class, 'union']);
        $this->router()->get('alternate', [PathSchemaNameCollisionController::class, 'alternateUnion']);

        $assembler = $this->makeAssembler();
        $public    = $assembler->assemble('public')['components']['schemas'];
        $internal  = $assembler->assemble('internal')['components']['schemas'];

        self::assertIsArray($public);
        self::assertIsArray($internal);
        self::assertSame(['title' => 'Signed In Shape', ...SignedInShape::schema()], $public['SignedInShape']);
        self::assertSame(['title' => 'Signed In Shape', ...AlternateSignedInShape::schema()], $internal['SignedInShape']);
    }

    /**
     * Test that the classes a declared shape references export their components
     * in the audience reaching the shape only.
     *
     * @return void
     */
    public function testReferencedClassesExportOnlyInTheAudienceReachingTheShape(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => ['posture' => 'allowlist'],
        ]);
        $this->router()->get('referencing', [PathResponseSchemaController::class, 'referencing']);

        $assembler = $this->makeAssembler();
        $public    = $assembler->assemble('public')['components']['schemas'];
        $internal  = $assembler->assemble('internal')['components']['schemas'];
        $exported  = ['ReferencingShape', 'WidgetShape', 'VerificationMethod', 'User'];

        self::assertIsArray($public);
        self::assertIsArray($internal);
        self::assertSame(['title' => 'Referencing Shape', 'type' => 'object', 'properties' => [
            'method'  => ['$ref' => '#/components/schemas/VerificationMethod'],
            'choices' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/VerificationMethod', 'enum' => ['sms']]],
            'widget'  => ['$ref' => '#/components/schemas/WidgetShape'],
            'user'    => ['$ref' => '#/components/schemas/User'],
            'owner'   => ['$ref' => '#/components/schemas/User'],
        ], 'required' => ['method', 'choices', 'widget']], $public['ReferencingShape']);
        self::assertSame(['title' => 'Widget Shape', ...WidgetShape::schema()], $public['WidgetShape']);
        self::assertSame($exported, array_values(array_intersect($exported, array_keys($public))));
        self::assertSame([], array_intersect($exported, array_keys($internal)));
    }

    /**
     * Test that the audience's webhooks follow the paths, their payloads,
     * header components and tags reaching the document.
     *
     * @return void
     */
    public function testWebhooksFollowThePathsAndReachTheirSchemasHeadersAndTags(): void
    {
        $this->config()->set('api-toolkit.openapi.tags', ['User']);
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class, SessionStartedWebhook::class]);
        $this->config()->set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);
        $this->config()->set('api-toolkit.openapi.webhooks.event_property', 'type');
        $this->config()->set('api-toolkit.openapi.webhooks.headers', ['Webhook-Id' => []]);
        $this->useDocsDirectory(['webhooks/user.updated.md' => 'Sent when a user changes.']);

        $document = $this->assemble();

        self::assertSame(['openapi', 'info', 'paths', 'webhooks', 'components', 'tags'], array_keys($document));
        self::assertIsArray($document['webhooks']);
        self::assertSame(['user.updated', 'session.started'], array_keys($document['webhooks']));

        $updated = $document['webhooks']['user.updated']['post'];

        self::assertSame('Sent when a user changes.', $updated['description']);
        self::assertSame(
            ['description' => 'The resource the event happened to.', '$ref' => '#/components/schemas/User'],
            $updated['requestBody']['content']['application/json']['schema']['properties']['data'],
        );
        self::assertSame([['name' => 'User'], ['name' => 'Sessions']], $document['tags']);
        self::assertSame(
            ['CursorPaginationLinks', 'CursorPaginationMeta', 'MfaChallenge', 'Organization', 'PaginationLinks', 'PaginationMeta', 'SignedInShape', 'User', 'UserStatus'],
            array_keys((array) $document['components']['schemas']),
        );
        self::assertSame(['name' => 'Webhook-Id', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']], $document['components']['parameters']['Webhook-Id']);
        self::assertValidDocument($document);
    }

    /**
     * Test that webhooks fill the configured payload property in a valid
     * document, leaving the envelope's data property as it declares it.
     *
     * @return void
     */
    public function testWebhooksFillTheConfiguredPayloadProperty(): void
    {
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class]);
        $this->config()->set('api-toolkit.openapi.webhooks.envelope', PayloadEnvelope::class);
        $this->config()->set('api-toolkit.openapi.webhooks.payload_property', 'payload');
        $this->config()->set('api-toolkit.openapi.webhooks.event_property', 'type');

        $document = $this->assemble();

        self::assertIsArray($document['webhooks']);

        $properties = $document['webhooks']['user.updated']['post']['requestBody']['content']['application/json']['schema']['properties'];

        self::assertSame(['title' => 'Payload', 'description' => 'The resource the event happened to.', '$ref' => '#/components/schemas/User'], $properties['payload']);
        self::assertSame(['type' => 'object', 'description' => 'Delivery metadata.'], $properties['data']);
        self::assertValidDocument($document);
    }

    /**
     * Test that a webhook declaring its own responses exports them in a valid
     * document, beside a webhook listing the configured ones.
     *
     * @return void
     */
    public function testWebhookDeclaringResponsesExportsThemInAValidDocument(): void
    {
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [EndpointTestedWebhook::class, UserUpdatedWebhook::class]);

        $document = $this->assemble();

        self::assertIsArray($document['webhooks']);
        self::assertSame(
            ['2XX' => ['description' => 'The receiver is reachable.'], 'default' => ['description' => 'The test failed; it is not retried.']],
            $document['webhooks']['endpoint.tested']['post']['responses'],
        );
        self::assertSame(['2XX' => ['description' => 'The receiver accepted the request.']], $document['webhooks']['user.updated']['post']['responses']);
        self::assertValidDocument($document);
    }

    /**
     * Test that a schema reached only through a webhook header's schema, and
     * those it references in turn, survive pruning in both modes.
     *
     * @return void
     */
    public function testSchemaReachedOnlyThroughAWebhookHeaderSurvivesPruning(): void
    {
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [SessionStartedWebhook::class]);
        $this->config()->set('api-toolkit.openapi.webhooks.headers', ['Webhook-Actor' => ['schema' => ['$ref' => '#/components/schemas/User']]]);
        $this->publishVersions(static function (): void {});

        $assembler = $this->makeAssembler();

        foreach ([$assembler->assemble(), $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'))] as $document) {
            self::assertSame(
                ['CursorPaginationLinks', 'CursorPaginationMeta', 'MfaChallenge', 'Organization', 'PaginationLinks', 'PaginationMeta', 'SignedInShape', 'User', 'UserStatus'],
                array_keys((array) $document['components']['schemas']),
            );
        }
    }

    /**
     * Test that a document sending no webhook carries no webhooks object and no
     * webhook header components.
     *
     * @return void
     */
    public function testDocumentSendingNoWebhookCarriesNoWebhooksOrHeaders(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [SessionStartedWebhook::class]);
        $this->config()->set('api-toolkit.openapi.webhooks.headers', ['Webhook-Id' => []]);
        $this->registerUserRoutes();

        $assembler = $this->makeAssembler();
        $internal  = $assembler->assemble('internal');

        self::assertArrayNotHasKey('webhooks', $internal);
        self::assertArrayNotHasKey('Webhook-Id', (array) $internal['components']['parameters']);
        self::assertArrayNotHasKey('SignedInShape', (array) $internal['components']['schemas']);
        self::assertArrayHasKey('Webhook-Id', (array) $assembler->assemble('public')['components']['parameters']);
    }

    /**
     * Test that a versioned document sends only the webhooks of its version,
     * each reshaped by the newer changes naming it and none negotiated, and
     * keeps only the tags they use.
     *
     * @return void
     */
    public function testVersionedDocumentSendsTheWebhooksOfItsVersion(): void
    {
        $this->config()->set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class, PaymentFailedWebhook::class]);
        $this->config()->set('api-toolkit.openapi.tags', ['User', 'Webhooks']);

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->operation('user.updated', static fn (array $operation): array => [...$operation, 'summary' => 'A user changed']);
        });

        $assembler = $this->makeAssembler();
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));

        self::assertIsArray($older['webhooks']);
        self::assertIsArray($newer['webhooks']);
        self::assertSame(['user.updated'], array_keys($older['webhooks']));

        $updated = $older['webhooks']['user.updated']['post'];

        self::assertIsArray($updated);
        self::assertSame('A user changed', $updated['summary']);
        self::assertArrayNotHasKey('parameters', $updated);
        self::assertIsArray($updated['responses']);
        self::assertSame(['2XX'], array_keys($updated['responses']));
        self::assertSame([['name' => 'User']], $older['tags']);
        self::assertSame(['user.updated', 'invoice.payment_failed'], array_keys($newer['webhooks']));
        self::assertSame([['name' => 'User'], ['name' => 'Webhooks']], $newer['tags']);
        self::assertSame('A user was updated', $newer['webhooks']['user.updated']['post']['summary']);
    }

    /**
     * Test that nothing configured adds no operationId, summary, top-level tags
     * or tag groups.
     *
     * @return void
     */
    public function testNothingConfiguredAddsNoOperationDocumentation(): void
    {
        $this->registerUserRoutes();

        $document = $this->assemble();

        self::assertArrayNotHasKey('tags', $document);
        self::assertArrayNotHasKey('x-tagGroups', $document);
        self::assertIsArray($document['paths']);

        foreach ($document['paths'] as $operations) {
            self::assertIsArray($operations);

            foreach ($operations as $operation) {
                self::assertIsArray($operation);
                self::assertArrayNotHasKey('operationId', $operation);
                self::assertArrayNotHasKey('summary', $operation);
            }
        }
    }

    /**
     * Test that an operation description reaches its operation, and the tag
     * list follows the components.
     *
     * @return void
     */
    public function testDescriptionsAndTagsReachTheDocument(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);
        $this->config()->set('api-toolkit.openapi.tags', ['User']);

        $this->useDocsDirectory(['operations/path-fixture.index.md' => 'Lists the users.']);
        $this->registerUserRoutes();

        $document = $this->assemble();

        self::assertSame('Lists the users.', $document['paths']['/users']['get']['description']);
        self::assertSame('path-fixture.index', $document['paths']['/users']['get']['operationId']);
        self::assertSame(['openapi', 'info', 'paths', 'components', 'tags'], array_keys($document));
        self::assertSame([['name' => 'User']], $document['tags']);
    }

    /**
     * Test that the tags nest under the tag groups in the configured order of
     * groups and their tags, with x-tagGroups kept.
     *
     * @return void
     */
    public function testTagsNestUnderTheTagGroups(): void
    {
        $this->config()->set('api-toolkit.openapi.tags', ['Widgets', 'User', 'Reports']);
        $this->config()->set('api-toolkit.openapi.tag_groups', ['Accounts' => ['Reports', 'User']]);
        $this->useDocsDirectory(['tag-groups/Accounts.md' => 'Sign-in and profiles.']);

        $this->registerUserRoutes();
        $this->router()->get('widgets', [PathTaggedController::class, 'index']);
        $this->router()->get('reports', [PathTaggedController::class, 'report']);

        $document = $this->assemble();

        self::assertSame(['openapi', 'info', 'paths', 'components', 'tags', 'x-tagGroups'], array_keys($document));
        self::assertSame(
            [
                ['name' => 'Accounts', 'kind' => 'nav', 'description' => 'Sign-in and profiles.'],
                ['name' => 'Reports', 'parent' => 'Accounts'],
                ['name' => 'User', 'parent' => 'Accounts'],
                ['name' => 'Other', 'kind' => 'nav'],
                ['name' => 'Widgets', 'parent' => 'Other'],
            ],
            $document['tags'],
        );
        self::assertSame(
            [['name' => 'Accounts', 'description' => 'Sign-in and profiles.', 'tags' => ['Reports', 'User']], ['name' => 'Other', 'tags' => ['Widgets']]],
            $document['x-tagGroups'],
        );
        self::assertValidDocument($document);
    }

    /**
     * Test that a group, the default one included, named like a tag it holds is
     * that tag, keeping its description and extensions.
     *
     * @return void
     */
    public function testGroupNamedLikeItsTagIsThatTag(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_groups', ['User' => ['User', 'Reports']]);
        $this->config()->set('api-toolkit.openapi.default_tag_group', 'Widgets');
        $this->config()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-displayName' => 'People']]);
        $this->useDocsDirectory(['tags/User.md' => 'People.', 'tag-groups/User.md' => 'Accounts.']);

        $this->registerUserRoutes();
        $this->router()->get('widgets', [PathTaggedController::class, 'index']);
        $this->router()->get('reports', [PathTaggedController::class, 'report']);
        $this->router()->get('archive', [PathPlainController::class, 'index']);

        $document = $this->assemble();

        self::assertSame(
            [
                ['name' => 'User', 'description' => 'People.', 'x-displayName' => 'People'],
                ['name' => 'Reports', 'parent' => 'User'],
                ['name' => 'Widgets'],
                ['name' => 'PathPlain', 'parent' => 'Widgets'],
            ],
            $document['tags'],
        );
        self::assertSame('Accounts.', $document['x-tagGroups'][0]['description']);
        self::assertValidDocument($document);
    }

    /**
     * Test that a tag's extensions reach its object in the tag list, left as
     * given.
     *
     * @return void
     */
    public function testTagExtensionsReachTheTagList(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-displayName' => 'People', 'x-meta' => ['schema' => []]]]);

        $this->registerUserRoutes();

        $document = $this->assemble();

        self::assertSame(['openapi', 'info', 'paths', 'components', 'tags'], array_keys($document));
        self::assertSame([['name' => 'User', 'x-displayName' => 'People', 'x-meta' => ['schema' => []]]], $document['tags']);
    }

    /**
     * Test that one audience's export fails on another audience's orphaned
     * file.
     *
     * @return void
     */
    public function testExportFailsOnAnotherAudiencesOrphanedFile(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $dir = $this->useDocsDirectory(['audiences/internal/tags/Ghost.md' => 'Ghost.']);

        $this->registerUserRoutes();

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The tag description [%s/audiences/internal/tags/Ghost.md] matches no tag in the [internal] audience.', $dir),
            '/',
        ) . '$/');

        $this->makeAssembler()->assemble('public');
    }

    /**
     * Test that one audience's export fails on another audience's orphaned
     * example file.
     *
     * @return void
     */
    public function testExportFailsOnAnotherAudiencesOrphanedExampleFile(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $dir = $this->useDocsDirectory(['audiences/internal/examples/user.json' => '{}']);

        $this->registerUserRoutes();

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessage(sprintf('The example file [%s/audiences/internal/examples/user.json] is named by no example declaration in the [internal] audience.', $dir));

        $this->makeAssembler()->assemble('public');
    }

    /**
     * Test that a schema file describes its resource's component schema alone.
     *
     * @return void
     */
    public function testSchemaFilesDescribeResourceSchemas(): void
    {
        $this->registerUserRoutes();

        $plain = $this->assemble()['components']['schemas'];

        $this->useDocsDirectory(['schemas/User.md' => "Accounts.\n"]);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($plain['User']);
        self::assertSame(['description' => 'Accounts.', ...$plain['User']], $schemas['User']);
        self::assertSame($plain['Organization'], $schemas['Organization']);
    }

    /**
     * Test that a resource's schema file is named by its #[SchemaName], not by
     * its class.
     *
     * @return void
     */
    public function testSchemaNameKeysTheSchemaFile(): void
    {
        $this->registerUserRoutes();
        $this->useDocsDirectory(['schemas/CustomName.md' => 'Accounts.']);

        $assembler = $this->makeAssembler([User::class => CustomNamedResource::class]);

        self::assertSame('Accounts.', $assembler->assemble()['components']['schemas']['CustomName']['description']);

        $dir = $this->useDocsDirectory(['schemas/CustomNamed.md' => 'Accounts.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/schemas/CustomNamed.md] matches no resource schema in any audience.', $dir),
            '/',
        ) . '$/');

        $assembler->assemble();
    }

    /**
     * Provide components a document holds that no resource derives.
     *
     * @return iterable<string, array{string}>
     */
    public static function nonResourceSchemaProvider(): iterable
    {
        yield 'enum' => ['UserStatus'];
        yield 'filter document' => ['UserFilters'];
        yield 'envelope' => ['PaginationMeta'];
        yield 'error envelope' => ['Error10001'];
        yield 'declared shape' => ['WidgetShape'];
    }

    /**
     * Test that a schema file naming a component no resource derives fails the
     * export.
     *
     * @param  string  $name
     * @return void
     */
    #[DataProvider('nonResourceSchemaProvider')]
    public function testNonResourceSchemaFileFailsTheExport(string $name): void
    {
        $this->registerUserRoutes();
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);

        $schemas = $this->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertArrayHasKey($name, $schemas);

        $dir = $this->useDocsDirectory(['schemas/' . $name . '.md' => 'Described.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/schemas/%s.md] matches no resource schema in any audience.', $dir, $name),
            '/',
        ) . '$/');

        $this->assemble();
    }

    /**
     * Test that a shared or audience file for a resource the audience's
     * document does not reach is accepted and left unused.
     *
     * @return void
     */
    public function testUnreachedResourceFileIsAcceptedAndUnused(): void
    {
        $this->registerUserRoutes();
        $this->useDocsDirectory(['schemas/Tag.md' => 'Labels.', 'audiences/public/schemas/Tag.md' => 'Public labels.']);

        $schemas = $this->makeAssembler([...self::RESOURCE_MAP, Tag::class => TagResource::class])->assemble()['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertArrayNotHasKey('Tag', $schemas);
        self::assertArrayHasKey('User', $schemas);
    }

    /**
     * Test that one audience's export fails on another audience's orphaned
     * schema file.
     *
     * @return void
     */
    public function testExportFailsOnAnotherAudiencesOrphanedSchemaFile(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $dir = $this->useDocsDirectory(['audiences/internal/schemas/Ghost.md' => 'Ghost.']);

        $this->registerUserRoutes();

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/audiences/internal/schemas/Ghost.md] matches no resource schema in the [internal] audience.', $dir),
            '/',
        ) . '$/');

        $this->makeAssembler()->assemble('public');
    }

    /**
     * Test that a version's change hooks receive the schema description and may
     * replace or remove it in the versions before the change.
     *
     * @return void
     */
    public function testVersionHooksSeeTheSchemaDescription(): void
    {
        $this->useDocsDirectory(['schemas/User.md' => 'Accounts.']);
        $this->router()->get('users', [PathFixtureController::class, 'index'])->middleware('api')->name('users.index');

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->schema(UserResource::class, static function (array $schema): array {
                self::assertSame('Accounts.', $schema['description'] ?? null);

                return [...$schema, 'description' => 'Legacy accounts.'];
            });
        });

        $assembler = $this->makeAssembler();
        $replaced  = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));

        $this->publishVersions(static function (VersionedDocument $document): void {
            $document->schema(UserResource::class, static fn (array $schema): array => array_diff_key($schema, ['description' => true]));
        });

        $removed = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer   = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));

        self::assertSame('Legacy accounts.', $replaced['components']['schemas']['User']['description']);
        self::assertIsArray($removed['components']['schemas']['User']);
        self::assertArrayNotHasKey('description', $removed['components']['schemas']['User']);
        self::assertSame('Accounts.', $newer['components']['schemas']['User']['description']);
        self::assertSame('Accounts.', $assembler->assemble('public')['components']['schemas']['User']['description']);
    }

    /**
     * Test that the undeclared default audience's files pass on another
     * audience's export.
     *
     * @return void
     */
    public function testUndeclaredDefaultAudiencesFilesPassOnAnotherExport(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['internal' => []]);

        $this->useDocsDirectory(['audiences/public/tags/User.md' => 'Accounts.']);
        $this->registerUserRoutes();

        self::assertSame([['name' => 'User']], $this->makeAssembler()->assemble('internal')['tags']);
        self::assertSame([['name' => 'User', 'description' => 'Accounts.']], $this->makeAssembler()->assemble()['tags']);
    }

    /**
     * Test that a namespace-mapped tag reaches the operation and the top-level
     * tag list with its description.
     *
     * @return void
     */
    public function testNamespaceMappedTagReachesTheOperationAndTheTagList(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        $this->useDocsDirectory(['tags/Billing.md' => 'Invoices and payments.']);
        $this->router()->get('invoices', [InvoiceController::class, 'index']);

        $document = $this->assemble();

        self::assertSame(['Billing'], $document['paths']['/invoices']['get']['tags']);
        self::assertSame([['name' => 'Billing', 'description' => 'Invoices and payments.']], $document['tags']);
    }

    /**
     * Test that a namespace-mapped tag alone does not export the top-level tag
     * list.
     *
     * @return void
     */
    public function testNamespaceMapAloneExportsNoTagList(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        $this->router()->get('invoices', [InvoiceController::class, 'index']);

        $document = $this->assemble();

        self::assertSame(['Billing'], $document['paths']['/invoices']['get']['tags']);
        self::assertArrayNotHasKey('tags', $document);
    }

    /**
     * Test that by default the paths and their operations follow the route
     * order.
     *
     * @return void
     */
    public function testRegistrationOrderKeepsRouteOrder(): void
    {
        $this->registerOutOfOrderRoutes();

        self::assertSame(
            ['/users/{user}' => ['get', 'patch', 'put'], '/posts' => ['get'], '/users' => ['post', 'get']],
            self::operationsOf($this->assemble()),
        );
    }

    /**
     * Test that resource order moves an item path after its collection and
     * orders each path's operations by method, leaving the components, tags and
     * tag groups as the route order builds them.
     *
     * @return void
     */
    public function testResourceOrderOrdersPathsAndOperations(): void
    {
        $this->config()->set('api-toolkit.openapi.tag_groups', ['Accounts' => ['User']]);

        $this->registerOutOfOrderRoutes();

        $registered = $this->assemble();

        $this->config()->set('api-toolkit.openapi.operation_order', 'resource');

        $ordered = $this->assemble();
        $schemes = $ordered['components']['securitySchemes'];

        self::assertSame(
            ['/posts' => ['get'], '/users' => ['get', 'post'], '/users/{user}' => ['get', 'put', 'patch']],
            self::operationsOf($ordered),
        );
        self::assertIsArray($schemes);
        self::assertSame(['bearerAuth', 'cookieAuth'], array_keys($schemes));
        self::assertSame(json_encode($registered['components']), json_encode($ordered['components']));
        self::assertSame($registered['tags'], $ordered['tags']);
        self::assertSame($registered['x-tagGroups'], $ordered['x-tagGroups']);
    }

    /**
     * Test that each audience's paths are ordered on their own, so a collection
     * another audience documents pulls no item path.
     *
     * @return void
     */
    public function testResourceOrderPairsPathsWithinEachAudience(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);
        $this->config()->set('api-toolkit.openapi.operation_order', 'resource');

        $router = $this->router();
        $router->get('users/{user}', [PathFixtureController::class, 'show']);
        $router->get('posts', [PathFixtureController::class, 'index']);
        $router->get('users', [PathFixtureController::class, 'index'])->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $assembler = $this->makeAssembler();

        self::assertSame(['/users/{user}', '/posts'], array_keys((array) $assembler->assemble('public')['paths']));
        self::assertSame(['/posts', '/users', '/users/{user}'], array_keys((array) $assembler->assemble('internal')['paths']));
    }

    /**
     * Test that resource order keeps an empty paths value a JSON object.
     *
     * @return void
     */
    public function testResourceOrderKeepsEmptyPathsAnObject(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_order', 'resource');

        self::assertSame('{}', json_encode($this->assembleEmptyAudience()['paths']));
    }

    /**
     * Test that a versioned document is ordered on the paths it exports, those
     * a change hook adds included and those the version removes left out.
     *
     * @return void
     */
    public function testResourceOrderFollowsTheVersionedPaths(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_order', 'resource');

        $this->publishVersions(static function (VersionedDocument $document): void {
            $replaced = $document->toArray();
            $paths    = (array) $replaced['paths'];

            $paths['/users/{id}'] = ['get' => ['responses' => ['200' => ['description' => 'OK']]]];

            $document->replace([...$replaced, 'paths' => $paths]);
        });

        $router = $this->router();
        $router->get('reports/{report}', [PathFixtureController::class, 'show'])->middleware('api');
        $router->get('users', [PathFixtureController::class, 'index'])->middleware('api');
        $router->get('reports', [PathFixtureController::class, 'index'])->middleware('api')->name('reports.legacy');

        $assembler = $this->makeAssembler();
        $older     = $assembler->assemble('public', VersioningSettings::registry()->get('2026-01-01'));
        $newer     = $assembler->assemble('public', VersioningSettings::registry()->get('2027-01-01'));

        self::assertSame(['/users', '/users/{id}', '/reports', '/reports/{report}'], array_keys((array) $older['paths']));
        self::assertSame(['/reports/{report}', '/users'], array_keys((array) $newer['paths']));
    }

    /**
     * Define the database migrations.
     *
     * @return void
     */
    #[\Override]
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->createDocumentTables();
    }

    /**
     * Expect the export to fail on a component name derived by two sources.
     *
     * @param  string  $name
     * @param  string  $first
     * @param  string  $second
     * @return void
     */
    private function expectCollision(string $name, string $first, string $second): void
    {
        $this->expectException(SchemaNameCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The OpenAPI component schema name "%s" is derived by both [%s] and [%s].'
                . ' Disambiguate one with the #[SchemaName] attribute.',
            $name,
            $first,
            $second,
        ));
    }

    /**
     * List the filter document components among the schemas, sorted.
     *
     * @param  array<array-key, mixed>  $schemas
     * @return list<string>
     */
    private function filterDocumentsIn(array $schemas): array
    {
        $names = array_values(array_filter(array_map('strval', array_keys($schemas)), static fn (string $name): bool => str_ends_with($name, 'Filters')));

        sort($names);

        return $names;
    }

    /**
     * Publish a version, and a newer one removing the legacy reports with a
     * change running the given document hook.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument): void  $onDocument
     * @return void
     */
    private function publishVersions(\Closure $onDocument): void
    {
        $this->config()->set('api-toolkit.versioning.versions', [
            ['date' => '2026-01-01'],
            ['date' => '2027-01-01', 'changes' => [RemoveLegacyReports::class, ScriptedChange::class]],
        ]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: $onDocument));
    }

    /**
     * Assemble a document from real builders over a stubbed catalogue.
     *
     * @return array<string, mixed>
     */
    private function assemble(): array
    {
        return $this->makeAssembler()->assemble();
    }

    /**
     * Assemble a document for an allowlist audience no route opts into.
     *
     * @return array<string, mixed>
     */
    private function assembleEmptyAudience(): array
    {
        $this->config()->set('api-toolkit.openapi.audiences', [
            'partner' => ['posture' => 'allowlist'],
        ]);

        return $this->makeAssembler()->assemble('partner');
    }

    /**
     * Build an assembler from the real builders over the resource map.
     *
     * @param  array<class-string, class-string>  $resourceMap
     * @return \SineMacula\ApiToolkit\OpenApi\OpenApiAssembler
     */
    private function makeAssembler(array $resourceMap = self::RESOURCE_MAP): OpenApiAssembler
    {
        $catalogue = $this->makeCatalogue($resourceMap);

        assert($this->app !== null);

        $enums          = new EnumSchemaRegistry;
        $definedSchemas = new DefinedSchemaRegistry;
        $references     = new SchemaReferenceResolver(new ClassSchemaResolver($catalogue, $definedSchemas), $enums);
        $errors         = new ErrorResponseBuilder(
            new RouteMiddlewareResolver($this->router()),
            new ThrowsErrorResolver(new ClassNameResolver),
            new ResponseHeaderResolver,
            new ErrorExampleBuilder($catalogue),
            ExceptionMap::fromConfig(),
        );

        return new OpenApiAssembler(
            new ResourceSchemaBuilder(
                $catalogue,
                $this->resolver($enums),
                $this->app->make(SchemaIntrospector::class),
                new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
            ),
            new QueryParameterBuilder($catalogue, new QueryExampleBuilder($catalogue, new ColumnLiteral($this->app->make(SchemaIntrospector::class)))),
            $errors,
            new PathBuilder(
                new EnvelopeBuilder,
                new RequestBodyResolver(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
                new SecuritySchemeResolver(new SecuritySchemeMapper, new RouteMiddlewareResolver($this->router())),
                new QueryParameterBuilder($catalogue, new QueryExampleBuilder($catalogue, new ColumnLiteral($this->app->make(SchemaIntrospector::class)))),
                new PathParameterBuilder(
                    $this->router(),
                    new RoutePatternTranslator,
                    new RouteKeySchemaResolver($catalogue, $this->resolver($enums), new RoutePatternTranslator, $enums, $this->app),
                    $enums,
                ),
                $errors,
                new SuccessResponseBuilder(
                    new EnvelopeBuilder,
                    new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, $definedSchemas), new EnvelopeBuilder),
                    new ResponseHeaderResolver,
                    new ResponseStatusResolver,
                ),
                new RouteMiddlewareResolver($this->router()),
                new DeclaredExampleBuilder(new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, $definedSchemas), new EnvelopeBuilder)),
            ),
            new SecuritySchemeResolver(new SecuritySchemeMapper, new RouteMiddlewareResolver($this->router())),
            new EnumSchemaBuilder,
            $enums,
            new DocManualAssembler,
            $definedSchemas,
            new DefinedSchemaBuilder($references, $definedSchemas, $enums),
            new ErrorExampleBuilder($catalogue),
            new DocumentedRouteCollector($this->router(), $catalogue, new AudienceResolver, new AudienceConfiguration, new DocumentableRouteFilter, new TagResolver),
            new OperationDescriptions,
            new TagList,
            new FilterSchemaBuilder(
                $catalogue,
                new ColumnLiteral($this->app->make(SchemaIntrospector::class)),
                $enums,
                new ScopeSchemaBuilder(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder($enums))),
            ),
            new ErrorCodeList($catalogue, new ErrorExampleBuilder($catalogue), $this->app->make(GlobalErrorResolver::class)),
            new DocumentedWebhookCollector($this->router(), new AudienceResolver, new AudienceConfiguration, new TagResolver, new ClassSchemaResolver($catalogue, $definedSchemas)),
            new WebhookBuilder(new ClassSchemaResolver($catalogue, $definedSchemas), $references),
        );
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
     * Register a user resource out of resource order, an authenticated item
     * path first and a collection between it and its own collection.
     *
     * @return void
     */
    private function registerOutOfOrderRoutes(): void
    {
        $this->configureGuards();

        $router = $this->router();

        $router->get('users/{user}', [PathFixtureController::class, 'show'])->middleware('auth:api');
        $router->get('posts', [PathFixtureController::class, 'index'])->middleware('auth:web');
        $router->post('users', [PathFixtureController::class, 'store']);
        $router->get('users', [PathFixtureController::class, 'index']);
        $router->patch('users/{user}', [PathFixtureController::class, 'update']);
        $router->put('users/{user}', [PathFixtureController::class, 'update']);
    }

    /**
     * List the methods of each path's operations, in document order.
     *
     * @param  array<string, mixed>  $document
     * @return array<array-key, list<array-key>>
     */
    private static function operationsOf(array $document): array
    {
        return array_map(static fn (mixed $item): array => array_keys((array) $item), (array) $document['paths']);
    }

    /**
     * Configure the auth guards the security schemes are derived from.
     *
     * @return void
     */
    private function configureGuards(): void
    {
        $config = $this->config();

        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.api', ['driver' => 'jwt']);
        $config->set('auth.guards.web', ['driver' => 'session']);
        $config->set('auth.guards.admin', ['driver' => 'basic']);
    }

    /**
     * Get the config repository instance.
     *
     * @return \Illuminate\Contracts\Config\Repository
     */
    private function config(): ConfigRepository
    {
        assert($this->app !== null);

        /** @var \Illuminate\Contracts\Config\Repository */
        return $this->app->make('config');
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }

    /**
     * Build a stubbed catalogue with resources, operators and one error.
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

    /**
     * Build a real field-type resolver against the bound introspector.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\FieldTypeResolver
     */
    private function resolver(EnumSchemaRegistry $enums): FieldTypeResolver
    {
        assert($this->app !== null);

        return new FieldTypeResolver($this->app->make(SchemaIntrospector::class), new ColumnTypeMapper, $enums);
    }
}
