<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\OpenApi\Builder\PathBuilder;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\OpenApiAssembler;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Models\Article;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\OrganizationUserController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\UserArticleController;
use Tests\Fixtures\Resources\HeaderGatedArticleResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Parity test between the query nested actions declaring the single resource
 * they answer with honour and the query their exported operations document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PathBuilder::class)]
#[CoversClass(DocumentedRouteCollector::class)]
#[CoversClass(OpenApiAssembler::class)]
final class OpenApiDeclaredItemParityTest extends TestCase
{
    use RegistersApiExceptionHandler, ValidatesOpenApiDocuments;

    /** The documented path of the nested show */
    private const string PATH = '/organizations/{organization}/users/{user}';

    /** The pointer to the nested show's operation, encoded for a URI fragment */
    private const string OPERATION = '/paths/~1organizations~1%7Borganization%7D~1users~1%7Buser%7D/get';

    /** The pointer to the nested store's operation, encoded for a URI fragment */
    private const string STORE = '/paths/~1organizations~1%7Borganization%7D~1users/post';

    /** The pointer to the nested article show's operation, encoded for a URI fragment */
    private const string ARTICLE = '/paths/~1users~1%7Buser%7D~1articles~1%7Barticle%7D/get';

    /** @var array<class-string, class-string> The resource documented and rendered for each model */
    private const array RESOURCES = [
        User::class         => UserResource::class,
        Organization::class => OrganizationResource::class,
        Post::class         => PostResource::class,
        Article::class      => HeaderGatedArticleResource::class,
    ];

    /** @var int The key of the organization the user belongs to */
    private int $organization;

    /** @var int The key of the user shown */
    private int $user;

    /**
     * Route the nested actions beside the shown resource's own show, and seed a
     * user of an organization with a post.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SchemaCompiler::clearCache();

        $this->registerApiExceptionHandler();

        Config::set('api-toolkit.resources.resource_map', self::RESOURCES);
        Config::set('api-toolkit.openapi.servers', [['url' => 'http://localhost']]);

        Gate::define('view', static fn (?Authenticatable $user): bool => true);
        Gate::define('create', static fn (?Authenticatable $user): bool => true);

        Route::middleware([ParseApiQuery::class, SubstituteBindings::class])->group(static function (): void {
            Route::get('organizations/{organization}/users/{user}', [OrganizationUserController::class, 'show'])->scopeBindings();
            Route::post('organizations/{organization}/users', [OrganizationUserController::class, 'store']);
            Route::get('users/{user}/articles/{article}', [UserArticleController::class, 'show']);
            Route::get('users/{user}', [PathFixtureController::class, 'show']);
        });

        $organization = Organization::create(['name' => 'Acme', 'slug' => 'acme']);
        $user         = User::create(['name' => 'Ada', 'email' => 'ada@example.com', 'organization_id' => $organization->id]);

        Post::create(['user_id' => $user->id, 'title' => 'Hello', 'body' => 'Body', 'published' => true]);

        $this->organization = $organization->id;
        $this->user         = $user->id;
    }

    /**
     * Tear down each test, clearing the compiled schema cache.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        SchemaCompiler::clearCache();

        parent::tearDown();
    }

    /**
     * Test that the nested show takes the query parameters of the declared
     * resource's own show.
     *
     * @return void
     */
    public function testTakesTheQueryParametersOfTheDeclaredResourcesShow(): void
    {
        $document = $this->exportedDocument();

        $this->assertValidDocument($document);

        self::assertSame($this->queryParametersOf($document, '/users/{user}', 'get'), $this->queryParametersOf($document, self::PATH, 'get'));
    }

    /**
     * Test that every documented shaping parameter is answered with a body
     * valid against the documented schema.
     *
     * @return void
     */
    public function testEveryDocumentedShapingParameterIsAnswered(): void
    {
        $document = $this->exportedDocument();

        self::assertSame(['fields', 'aggregates'], array_column($this->queryParametersOf($document, self::PATH, 'get'), 'name'));
        self::assertSame(['_type' => 'users', 'id' => $this->user, 'name' => 'Ada'], $this->shown($document, 'fields[users]=name'));
        self::assertSame(
            ['_type' => 'users', 'id' => $this->user, 'aggregates' => ['posts_count' => 1]],
            $this->shown($document, 'fields[users]=aggregates&aggregates[users]=posts_count'),
        );
    }

    /**
     * Test that a write declaring the resource answers the shaping parameters
     * it documents.
     *
     * @return void
     */
    public function testAWriteAnswersTheDocumentedShapingParameters(): void
    {
        $document = $this->exportedDocument();
        $response = $this->postJson('/organizations/' . $this->organization . '/users?fields[users]=name')->assertCreated();
        $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $result   = $this->validateAgainstExported($document, self::STORE . '/responses/201/content/application~1json/schema', $payload);

        self::assertSame(['fields', 'aggregates'], array_column($this->queryParametersOf($document, '/organizations/{organization}/users', 'post'), 'name'));
        self::assertSame(['_type', 'id', 'name'], array_keys((array) $response->json('data')));
        self::assertSame('Zed', $response->json('data.name'));
        self::assertTrue($result->isValid(), $this->formatErrors($result));
    }

    /**
     * Test that a field or aggregate the resource does not declare is refused
     * with the documented validation failure.
     *
     * @return void
     */
    public function testASelectionTheResourceDoesNotDeclareIsRefusedAsDocumented(): void
    {
        $document = $this->exportedDocument();

        foreach (['fields[users]=password', 'aggregates[users]=nope'] as $query) {

            $response = $this->request($query)->assertStatus(422);
            $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
            $result   = $this->validateAgainstExported($document, self::OPERATION . '/responses/422/content/application~1json/schema', $payload);

            self::assertSame(10106, $response->json('error.code'), $query);
            self::assertTrue($result->isValid(), $this->formatErrors($result));
        }
    }

    /**
     * Test that the trashed scope a nested show documents for its declared
     * soft-deleting resource is answered as documented, refused where the
     * resource keeps trashed records hidden.
     *
     * @return void
     */
    public function testTheDocumentedTrashedScopeIsAnswered(): void
    {
        $document = $this->exportedDocument();
        $live     = Article::create(['user_id' => $this->user, 'title' => 'Live', 'slug' => 'live', 'body' => 'Body', 'summary' => 'Summary']);
        $trashed  = Article::create(['user_id' => $this->user, 'title' => 'Trashed', 'slug' => 'trashed', 'body' => 'Body', 'summary' => 'Summary']);

        $trashed->delete();

        self::assertSame(['fields', 'aggregates', 'trashed'], array_column($this->queryParametersOf($document, '/users/{user}/articles/{article}', 'get'), 'name'));

        $this->article($trashed, '', true)->assertNotFound();
        $this->article($live, 'trashed=only', true)->assertNotFound();

        foreach ([[$trashed, 'trashed=with'], [$trashed, 'trashed=only'], [$live, '']] as [$article, $query]) {

            $response = $this->article($article, $query, true)->assertOk();
            $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
            $result   = $this->validateAgainstExported($document, self::ARTICLE . '/responses/200/content/application~1json/schema', $payload);

            self::assertSame($article->id, $response->json('data.id'), $query);
            self::assertTrue($result->isValid(), $this->formatErrors($result));
        }

        $refused = $this->article($trashed, 'trashed=with', false)->assertStatus(422);
        $payload = json_decode((string) $refused->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $result  = $this->validateAgainstExported($document, self::ARTICLE . '/responses/422/content/application~1json/schema', $payload);

        self::assertTrue($result->isValid(), $this->formatErrors($result));
    }

    /**
     * Request the nested show under the query, assert it answers a body valid
     * against the documented schema, and return the item it holds.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $query
     * @return array<array-key, mixed>
     */
    private function shown(array $document, string $query): array
    {
        $response = $this->request($query)->assertOk();
        $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $result   = $this->validateAgainstExported($document, self::OPERATION . '/responses/200/content/application~1json/schema', $payload);

        self::assertTrue($result->isValid(), sprintf('The item for "%s" breaks its documented schema: %s', $query, $this->formatErrors($result)));

        return (array) $response->json('data');
    }

    /**
     * Request the organization's user under the query.
     *
     * @param  string  $query
     * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse>
     */
    private function request(string $query): TestResponse
    {
        return $this->getJson('/organizations/' . $this->organization . '/users/' . $this->user . '?' . $query);
    }

    /**
     * Request the user's article under the query, with the trashed gate open or
     * closed.
     *
     * @param  \Tests\Fixtures\Models\Article  $article
     * @param  string  $query
     * @param  bool  $open
     * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse>
     */
    private function article(Article $article, string $query, bool $open): TestResponse
    {
        return $this->getJson('/users/' . $this->user . '/articles/' . $article->id . '?' . $query, $open ? [HeaderGatedArticleResource::HEADER => '1'] : []);
    }

    /**
     * List the query parameters of the path's operation, each reference
     * resolved.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $path
     * @param  string  $verb
     * @return list<array<array-key, mixed>>
     */
    private function queryParametersOf(array $document, string $path, string $verb): array
    {
        $parameters = $document['paths'][$path][$verb]['parameters'] ?? null;

        self::assertIsArray($parameters);

        $resolved = [];

        foreach ($parameters as $parameter) {

            $parameter = is_array($parameter) && is_string($parameter['$ref'] ?? null) ? $this->resolveReference($document, $parameter['$ref']) : $parameter;

            if (!is_array($parameter) || $parameter['in'] !== 'query') {
                continue;
            }

            $resolved[] = $parameter;
        }

        return $resolved;
    }

    /**
     * Export the document the answers are held to.
     *
     * @return array<string, mixed>
     */
    private function exportedDocument(): array
    {
        assert($this->app !== null);

        return $this->app->make(ExportOpenApiComponents::class)->export()->document;
    }
}
