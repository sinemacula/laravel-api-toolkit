<?php

declare(strict_types = 1);

namespace Tests\Feature\Middleware;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery;
use SineMacula\ApiToolkit\Repositories\ApiRepository;
use SineMacula\ApiToolkit\Testing\Concerns\InteractsWithApiVersions;
use SineMacula\ApiToolkit\Versioning\Http\FilterFieldWalker;
use SineMacula\ApiToolkit\Versioning\Http\VersionedQuery;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Repositories\UserRepository;
use Tests\Fixtures\Resources\FilterableUserResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Versioning\RenameUserArticles;
use Tests\Fixtures\Versioning\RenameUserFullName;
use Tests\TestCase;

/**
 * Feature tests for upgrading requests from older API versions through the HTTP
 * kernel.
 *
 * The users' name was full_name before 2027-01-01, and their posts were
 * articles before 2026-06-01.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResolveApiVersion::class)]
#[CoversClass(VersionedRequest::class)]
#[CoversClass(VersionedQuery::class)]
#[CoversClass(FilterFieldWalker::class)]
#[CoversClass(UpgradeRejectedException::class)]
#[CoversClass(ApiRepository::class)]
final class ApiVersionRequestUpgradeTest extends TestCase
{
    use InteractsWithApiVersions, RegistersApiExceptionHandler;

    /**
     * Set up the users routes and seed users, two of them with posts.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-06-01', 'UTC'));

        $this->registerApiExceptionHandler();

        Config::set(ResourceDiscovery::RESOURCES_KEY, [FilterableUserResource::class, PostResource::class]);
        Config::set('api-toolkit.resources.resource_map', [Post::class => PostResource::class]);

        Route::middleware(['api', ParseApiQuery::class])->group(static function (): void {

            Route::get('/users', static fn (UserRepository $users): ApiResourceCollection => new ApiResourceCollection(
                $users->usingResource(FilterableUserResource::class)->withApiCriteria()->paginate(),
                FilterableUserResource::class,
            ))->name('users.index');

            Route::post('/users', static fn (Request $request): JsonResponse => new JsonResponse($request->validate(['name' => ['required', 'string']])))
                ->name('users.store');
        });

        $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $carol = User::create(['name' => 'Carol', 'email' => 'carol@example.com']);

        User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

        Post::create(['user_id' => $alice->id, 'title' => 'Alpha', 'body' => 'First']);
        Post::create(['user_id' => $carol->id, 'title' => 'Gamma', 'body' => 'Third']);
    }

    /**
     * Test that the oldest version's names are accepted in the fields, the
     * filters and the order.
     *
     * @return void
     */
    public function testOldNamesAreAcceptedInFieldsFiltersAndOrder(): void
    {
        $this->withApiVersion('2026-01-01')->getJson('/users?' . http_build_query([
            'fields'  => ['filterable_users' => 'full_name,articles'],
            'filters' => json_encode(['full_name' => ['$in' => ['Alice', 'Bob', 'Carol']], '$has' => 'articles']),
            'order'   => 'full_name:desc',
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Carol')
            ->assertJsonPath('data.0.posts.0.title', 'Gamma')
            ->assertJsonPath('data.1.name', 'Alice');
    }

    /**
     * Test that an old relation name is accepted in a relation filter and its
     * existence checks.
     *
     * @return void
     */
    public function testOldRelationNameIsAcceptedInRelationFilters(): void
    {
        $filters = ['articles' => ['title' => 'Gamma'], '$hasnt' => ['articles' => ['title' => 'Alpha']]];

        $this->withApiVersion('2026-01-01')->getJson('/users?' . http_build_query(['filters' => json_encode($filters)]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Carol');
    }

    /**
     * Test that a version is upgraded only by the changes after it, so a name
     * it no longer used is refused as the current contract refuses it.
     *
     * @return void
     */
    public function testVersionIsUpgradedOnlyByTheChangesAfterIt(): void
    {
        $this->withApiVersion('2026-06-01')->getJson('/users?' . http_build_query(['fields' => ['filterable_users' => 'full_name,posts']]))
            ->assertOk()
            ->assertJsonPath('data.0.posts.0.title', 'Alpha');

        $this->withApiVersion('2026-06-01')->getJson('/users?' . http_build_query(['fields' => ['filterable_users' => 'articles']]))
            ->assertStatus(422);

        $this->withApiVersion('2027-01-01')->getJson('/users?' . http_build_query(['fields' => ['filterable_users' => 'full_name']]))
            ->assertStatus(422);
    }

    /**
     * Test that the pagination links carry the query the client sent.
     *
     * @return void
     */
    public function testPaginationLinksCarryTheClientsQuery(): void
    {
        $sent = ['order' => 'full_name:desc', 'limit' => '1'];
        $next = $this->withApiVersion('2026-01-01')->getJson('/users?' . http_build_query($sent))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Carol')
            ->json('links.next');

        self::assertIsString($next);

        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

        self::assertSame([...$sent, 'page' => '2'], $query);

        $this->withApiVersion('2026-01-01')->getJson($next)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Bob');
    }

    /**
     * Test that a cursor page names the client's own URL as itself, and its
     * next page continues the client's order.
     *
     * @return void
     */
    public function testCursorLinksCarryTheClientsQuery(): void
    {
        $uri      = '/users?' . http_build_query(['limit' => '2', 'order' => 'full_name', 'pagination' => 'cursor']);
        $response = $this->withApiVersion('2026-01-01')->getJson($uri)
            ->assertOk()
            ->assertJsonPath('links.self', 'http://localhost' . $uri);

        $next = $response->json('links.next');

        self::assertIsString($next);
        self::assertStringContainsString('order=full_name', $next);

        $this->withApiVersion('2026-01-01')->getJson($next)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Carol');
    }

    /**
     * Test that the body is upgraded before the action validates it.
     *
     * @return void
     */
    public function testBodyIsUpgradedBeforeValidation(): void
    {
        $this->withApiVersion('2026-06-01')->postJson('/users', ['full_name' => 'Ada'])
            ->assertOk()
            ->assertExactJson(['name' => 'Ada']);

        $this->withApiVersion('2027-01-01')->postJson('/users', ['full_name' => 'Ada'])
            ->assertStatus(422);
    }

    /**
     * Test that renaming a field onto one the client also sent is refused in
     * the client's terms, under the client's version.
     *
     * @return void
     */
    public function testRenameOntoASentFieldIsRefused(): void
    {
        $response = $this->withApiVersion('2026-06-01')->postJson('/users', ['full_name' => 'Ada', 'name' => 'Grace'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 10106)
            ->assertHeader('Api-Version', '2026-06-01');

        self::assertSame(['name' => ['The "name" key cannot be sent together with "full_name".']], $response->json('error.meta'));
    }

    /**
     * Enable versioning with the versions renaming the users' fields.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    protected function defineEnvironment(mixed $app): void
    {
        parent::defineEnvironment($app);

        assert($app instanceof Application);

        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');

        $config->set('api-toolkit.versioning.enabled', true);
        $config->set('api-toolkit.versioning.versions', [
            ['date' => '2026-01-01'],
            ['date' => '2026-06-01', 'changes' => [RenameUserArticles::class]],
            ['date' => '2027-01-01', 'changes' => [RenameUserFullName::class]],
        ]);
    }
}
