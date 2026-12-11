<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Pagination\Cursor;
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
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\OrganizationUserController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Parity test between the query a nested index declaring the resource it lists
 * answers and the query its exported operation documents.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PathBuilder::class)]
#[CoversClass(DocumentedRouteCollector::class)]
#[CoversClass(OpenApiAssembler::class)]
final class OpenApiDeclaredCollectionParityTest extends TestCase
{
    use RegistersApiExceptionHandler, ValidatesOpenApiDocuments;

    /** The documented path of the nested index */
    private const string PATH = '/organizations/{organization}/users';

    /** The pointer to the nested index's operation, encoded for a URI fragment */
    private const string OPERATION = '/paths/~1organizations~1%7Borganization%7D~1users/get';

    /** @var array<class-string, class-string> The resource documented and rendered for each model */
    private const array RESOURCES = [
        User::class         => UserResource::class,
        Organization::class => OrganizationResource::class,
        Post::class         => PostResource::class,
    ];

    /** @var int The key of the organization whose users are listed */
    private int $organization;

    /**
     * Route the nested index beside the listed resource's own index, and seed
     * users in two organizations and none.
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

        Gate::define('viewAny', static fn (?Authenticatable $user): bool => true);

        Route::middleware([ParseApiQuery::class, SubstituteBindings::class])->group(static function (): void {
            Route::get('organizations/{organization}/users', [OrganizationUserController::class, 'index']);
            Route::get('users', [PathFixtureController::class, 'index']);
        });

        $this->seedUsers();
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
     * Test that the nested index takes the query parameters of the listed
     * resource's own index.
     *
     * @return void
     */
    public function testTakesTheQueryParametersOfTheListedResourcesIndex(): void
    {
        $document = $this->exportedDocument();

        self::assertSame($this->queryParametersOf($document, '/users'), $this->queryParametersOf($document, self::PATH));
    }

    /**
     * Test that every documented order key is answered with a documented page
     * of the organization's users.
     *
     * @return void
     */
    public function testEveryDocumentedOrderKeyIsAnswered(): void
    {
        $document = $this->exportedDocument();
        $keys     = $this->orderKeysOf($document);

        self::assertNotEmpty($keys);

        foreach ($keys as $key) {
            self::assertEqualsCanonicalizing(['Ada', 'Bob', 'Cy'], $this->listed($document, 'order=' . $key), $key);
        }
    }

    /**
     * Test that a filter on every documented key of the listed resource is
     * accepted by the documented schema and answered within the organization.
     *
     * @return void
     */
    public function testAFilterOnEveryDocumentedKeyIsAnswered(): void
    {
        $document = $this->exportedDocument();
        $keys     = $this->resolveReference($document, '#/components/schemas/UserFilters/properties');
        $filters  = [
            'id'              => [['id' => ['$gt' => 0]], ['Ada', 'Bob', 'Cy']],
            'name'            => [['name' => 'Ada'], ['Ada']],
            'email'           => [['email' => ['$in' => ['ada@example.com', 'dee@example.com']]], ['Ada']],
            'status'          => [['status' => ['$neq' => 'banned']], ['Ada', 'Bob']],
            'organization_id' => [['organization_id' => ['$notNull' => true]], ['Ada', 'Bob', 'Cy']],
            'organization'    => [['organization' => new \stdClass], ['Ada', 'Bob', 'Cy']],
            'posts'           => [['posts' => ['title' => 'Hello']], ['Ada']],
        ];

        self::assertIsArray($keys);
        self::assertSame(array_keys($filters), array_values(array_filter(array_keys($keys), static fn (int|string $key): bool => !str_starts_with((string) $key, '$'))));

        foreach ($filters as $key => [$filter, $names]) {

            $encoded = json_encode($filter, JSON_THROW_ON_ERROR);
            $result  = $this->validateAgainstExported($document, '/components/schemas/UserFilters', json_decode($encoded));

            self::assertTrue($result->isValid(), $this->formatErrors($result));
            self::assertEqualsCanonicalizing($names, $this->listed($document, 'filters=' . urlencode($encoded)), $key);
        }
    }

    /**
     * Test that the documented page size, page, cursor and fields parameters
     * are answered with the documented page shapes.
     *
     * @return void
     */
    public function testThePagingParametersAreAnswered(): void
    {
        $document = $this->exportedDocument();
        $maximum  = $this->resolveReference($document, '#/components/parameters/Limit/schema/maximum');

        self::assertIsInt($maximum);
        self::assertSame(['Ada', 'Bob', 'Cy'], $this->listed($document, 'limit=' . $maximum));
        self::assertSame(['Bob'], $this->listed($document, 'limit=1&page=2'));
        self::assertSame(['Ada'], $this->listed($document, 'pagination=cursor&limit=1'));

        $next = $this->request('pagination=cursor&limit=1')->json('links.next');

        self::assertIsString($next);

        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

        self::assertIsString($query['cursor']);
        self::assertSame(['Bob'], $this->listed($document, 'limit=1&cursor=' . $query['cursor']));
        self::assertSame([['_type' => 'users', 'id' => 1, 'name' => 'Ada']], $this->request('fields[users]=name&limit=1')->json('data'));
    }

    /**
     * Test that a key the document leaves out of the order or the filters is
     * refused with the documented validation failure.
     *
     * @return void
     */
    public function testAKeyTheDocumentLeavesOutIsRefusedAsDocumented(): void
    {
        $document = $this->exportedDocument();
        $schema   = $this->resolveReference($document, '#/components/schemas/UserFilters/properties');

        self::assertIsArray($schema);
        self::assertNotContains('organization_id', $this->orderKeysOf($document));
        self::assertArrayNotHasKey('password', $schema);

        foreach (['order=organization_id', 'filters=' . urlencode('{"password":"secret"}')] as $query) {

            $payload = json_decode((string) $this->request($query)->assertStatus(422)->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
            $result  = $this->validateAgainstExported($document, self::OPERATION . '/responses/422/content/application~1json/schema', $payload);

            self::assertTrue($result->isValid(), $this->formatErrors($result));
        }
    }

    /**
     * Test that the documented body holds only the two page shapes, refusing a
     * list served without its page.
     *
     * @return void
     */
    public function testTheDocumentedBodyHoldsOnlyThePageShapes(): void
    {
        $document = $this->exportedDocument();
        $pointer  = self::OPERATION . '/responses/200/content/application~1json/schema';
        $shapes   = $this->resolveReference($document, '#' . rawurldecode($pointer) . '/anyOf');
        $list     = (object) ['data' => [(object) ['_type' => 'users', 'id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']]];

        self::assertIsArray($shapes);
        self::assertCount(2, $shapes);
        self::assertFalse($this->validateAgainstExported($document, $pointer, $list)->isValid());
    }

    /**
     * Test that the documented cursor page continues on the listed model's key.
     *
     * @return void
     */
    public function testTheCursorPageExampleContinuesOnTheListedModelsKey(): void
    {
        $examples = $this->resolveReference($this->exportedDocument(), '#' . rawurldecode(self::OPERATION) . '/responses/200/content/application~1json/examples');
        $next     = json_decode(json_encode($examples, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['CursorPage']['value']['links']['next'] ?? null;

        self::assertIsString($next);

        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

        self::assertIsString($query['cursor']);
        self::assertSame(['users.id', '_pointsToNextItems'], array_keys(Cursor::fromEncoded($query['cursor'])?->toArray() ?? []));
    }

    /**
     * Request the nested index under the query, assert it answers a page valid
     * against the documented shape it renders, and list the names it holds.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $query
     * @return list<string>
     */
    private function listed(array $document, string $query): array
    {
        $response = $this->request($query)->assertOk();
        $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $shape    = $response->headers->has('Total-Count') ? 0 : 1;
        $result   = $this->validateAgainstExported($document, self::OPERATION . '/responses/200/content/application~1json/schema/anyOf/' . $shape, $payload);

        self::assertTrue($result->isValid(), sprintf('The page for "%s" breaks its documented schema: %s', $query, $this->formatErrors($result)));

        /** @var list<string> */
        return array_column((array) $response->json('data'), 'name');
    }

    /**
     * Request the organization's users under the query.
     *
     * @param  string  $query
     * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse>
     */
    private function request(string $query): TestResponse
    {
        return $this->getJson('/organizations/' . $this->organization . '/users?' . $query);
    }

    /**
     * List the query parameters of the path's GET, each reference resolved.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $path
     * @return list<mixed>
     */
    private function queryParametersOf(array $document, string $path): array
    {
        $parameters = $document['paths'][$path]['get']['parameters'] ?? null;

        self::assertIsArray($parameters);

        $resolved = [];

        foreach ($parameters as $parameter) {
            $resolved[] = is_array($parameter) && is_string($parameter['$ref'] ?? null) ? $this->resolveReference($document, $parameter['$ref']) : $parameter;
        }

        return array_values(array_filter($resolved, static fn (mixed $parameter): bool => is_array($parameter) && $parameter['in'] === 'query'));
    }

    /**
     * List the order keys the nested index documents.
     *
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function orderKeysOf(array $document): array
    {
        foreach ($this->queryParametersOf($document, self::PATH) as $parameter) {
            if (is_array($parameter) && $parameter['name'] === 'order') {
                /** @var list<string> */
                return $parameter['schema']['items']['enum'];
            }
        }

        self::fail('The nested index takes no order.');
    }

    /**
     * Seed three users of the listed organization, one banned and one with a
     * post, a user of another organization and a user of none.
     *
     * @return void
     */
    private function seedUsers(): void
    {
        $acme   = Organization::create(['name' => 'Acme', 'slug' => 'acme']);
        $globex = Organization::create(['name' => 'Globex', 'slug' => 'globex']);
        $ada    = User::create(['name' => 'Ada', 'email' => 'ada@example.com', 'organization_id' => $acme->id]);

        User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'organization_id' => $acme->id]);
        User::create(['name' => 'Cy', 'email' => 'cy@example.com', 'organization_id' => $acme->id, 'status' => 'banned']);
        User::create(['name' => 'Dee', 'email' => 'dee@example.com', 'organization_id' => $globex->id]);
        User::create(['name' => 'Eve', 'email' => 'eve@example.com']);

        Post::create(['user_id' => $ada->id, 'title' => 'Hello', 'body' => 'Body', 'published' => true]);

        $this->organization = $acme->id;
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
