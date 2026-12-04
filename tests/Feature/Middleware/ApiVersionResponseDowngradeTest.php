<?php

declare(strict_types = 1);

namespace Tests\Feature\Middleware;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\ApiExceptionHandler;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Resources\PolymorphicResource;
use SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery;
use SineMacula\ApiToolkit\Listeners\ApplyVersionDowngrades;
use SineMacula\ApiToolkit\Testing\Concerns\InteractsWithApiVersions;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceTree;
use SineMacula\ApiToolkit\Versioning\Resources\TreeResourceResponse;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Repositories\UserRepository;
use Tests\Fixtures\Resources\FilterableUserResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Versioning\DecodeMetaString;
use Tests\Fixtures\Versioning\DowngradePostHeadline;
use Tests\Fixtures\Versioning\DowngradeUserFullName;
use Tests\TestCase;

/**
 * Feature tests for downgrading responses and errors to older API versions
 * through the HTTP kernel.
 *
 * Users had a full_name before 2027-01-01; before 2026-06-01 posts had a
 * headline, users a summary, pages a pagination envelope and errors a string
 * code, validation answering 400.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResolveApiVersion::class)]
#[CoversClass(ApplyVersionDowngrades::class)]
#[CoversClass(Downgrader::class)]
#[CoversClass(ResourceTree::class)]
#[CoversClass(TreeResourceResponse::class)]
#[CoversClass(ApiExceptionHandler::class)]
final class ApiVersionResponseDowngradeTest extends TestCase
{
    use InteractsWithApiVersions, RegistersApiExceptionHandler;

    /** @var string The query selecting the users' names and posts */
    private const string FIELDS = 'fields[filterable_users]=name,posts&order=name:desc';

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
        Config::set('api-toolkit.resources.resource_map', [User::class => FilterableUserResource::class, Post::class => PostResource::class]);

        Route::middleware(['api', ParseApiQuery::class])->group(static function (): void {

            Route::get('/users', static fn (UserRepository $users): ApiResourceCollection => new ApiResourceCollection(
                $users->usingResource(FilterableUserResource::class)->withApiCriteria()->paginate(),
                FilterableUserResource::class,
            ))->name('users.index');

            Route::get('/users/{id}', static fn (int $id): FilterableUserResource => new FilterableUserResource(User::query()->findOrFail($id)))->name('users.show');

            Route::post('/users', static function (Request $request): JsonResponse {

                $user = User::create([...$request->validate(['name' => ['required', 'string']]), 'email' => 'new@example.com']);

                return (new FilterableUserResource($user))->response()->setStatusCode(202);
            })->middleware('idempotent')->name('users.store');

            Route::get('/feed', static fn (): mixed => PolymorphicResource::collection(User::query()->with('posts')->orderBy('id')->paginate()))->name('feed.index');
        });

        $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $carol = User::create(['name' => 'Carol', 'email' => 'carol@example.com']);

        User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

        Post::create(['user_id' => $alice->id, 'title' => 'Alpha', 'body' => 'First']);
        Post::create(['user_id' => $carol->id, 'title' => 'Gamma', 'body' => 'Third']);
    }

    /**
     * Test that the current version is served as the application implements it.
     *
     * @return void
     */
    public function testCurrentVersionIsServedAsImplemented(): void
    {
        $this->withApiVersion('2027-01-01')->getJson('/users?' . self::FIELDS)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Carol')
            ->assertJsonPath('data.0.posts.0.title', 'Gamma')
            ->assertJsonMissingPath('data.0.summary')
            ->assertJsonPath('meta.total', 3);
    }

    /**
     * Test that each older version is downgraded through every newer change,
     * newest first, each resource after the resources it holds.
     *
     * @return void
     */
    public function testOlderVersionsAreDowngradedThroughEveryNewerChange(): void
    {
        $this->withApiVersion('2026-06-01')->getJson('/users?' . self::FIELDS)
            ->assertOk()
            ->assertJsonPath('data.0.full_name', 'Carol')
            ->assertJsonMissingPath('data.0.name')
            ->assertJsonPath('data.0.posts.0.title', 'Gamma')
            ->assertJsonPath('meta.total', 3);

        $this->withApiVersion('2026-01-01')->getJson('/users?' . self::FIELDS)
            ->assertOk()
            ->assertJsonPath('data.0.full_name', 'Carol')
            ->assertJsonPath('data.0.posts.0.headline', 'Gamma')
            ->assertJsonPath('data.0.summary', ['Carol', 'Gamma'])
            ->assertJsonPath('data.1.summary', ['Bob'])
            ->assertJsonMissingPath('meta')
            ->assertJsonPath('pagination.total', 3);
    }

    /**
     * Test that a polymorphic page is downgraded by its members' resources, but
     * keeps the envelope of an operation no change names.
     *
     * @return void
     */
    public function testPolymorphicPageIsDowngradedByItsMembersResources(): void
    {
        $this->withApiVersion('2026-01-01')->getJson('/feed?fields[filterable_users]=name,posts')
            ->assertOk()
            ->assertJsonPath('data.0.full_name', 'Alice')
            ->assertJsonPath('data.0.posts.0.headline', 'Alpha')
            ->assertJsonPath('data.0.summary', ['Alice', 'Alpha'])
            ->assertJsonPath('meta.total', 3);
    }

    /**
     * Test that the status an action sets after serialising is kept, the body
     * upgraded and the response downgraded.
     *
     * @return void
     */
    public function testStatusSetAfterSerialisingIsKept(): void
    {
        $this->withApiVersion('2026-06-01')->postJson('/users', ['full_name' => 'Ada'])
            ->assertStatus(202)
            ->assertJsonPath('data.full_name', 'Ada')
            ->assertHeader('Api-Version', '2026-06-01');
    }

    /**
     * Test that a retry replays the downgraded response, stored once the action
     * finished.
     *
     * @return void
     */
    public function testRetryReplaysTheDowngradedResponse(): void
    {
        $send = fn (): TestResponse => $this->withApiVersion('2026-06-01')->withHeader('Idempotency-Key', 'ada-1')->postJson('/users', ['full_name' => 'Ada']);

        $send()->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');
        $send()->assertStatus(202)->assertJsonPath('data.full_name', 'Ada')->assertHeader('Idempotent-Replayed', 'true');

        self::assertSame(1, User::query()->where('name', 'Ada')->count());
    }

    /**
     * Test that a validation error is downgraded through each newer change's
     * error hook.
     *
     * @return void
     */
    public function testValidationErrorIsDowngraded(): void
    {
        $this->withApiVersion('2027-01-01')->postJson('/users')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 10106)
            ->assertJsonPath('error.meta.name.0', 'The name field is required.');

        $this->withApiVersion('2026-01-01')->postJson('/users')
            ->assertStatus(400)
            ->assertJsonPath('error.status', 400)
            ->assertJsonPath('error.code', '10106')
            ->assertJsonPath('error.meta.full_name.0', 'The name field is required.')
            ->assertJsonMissingPath('error.meta.name');
    }

    /**
     * Test that an upgrade's refusal is left in the client's terms, while any
     * other upgrade failure is downgraded like any error.
     *
     * @return void
     */
    public function testOnlyAnUpgradeRefusalEscapesTheDowngrade(): void
    {
        $this->withApiVersion('2026-01-01')->postJson('/users', ['full_name' => 'Ada', 'name' => 'Grace'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 10106)
            ->assertJsonPath('error.meta.name.0', 'The "name" key cannot be sent together with "full_name".');

        $this->withApiVersion('2026-01-01')->postJson('/users', ['meta' => '{'])
            ->assertStatus(500)
            ->assertJsonPath('error.code', '10001')
            ->assertHeader('Api-Version', '2026-01-01');
    }

    /**
     * Test that a downgraded response to a HEAD request stays without a body.
     *
     * @return void
     */
    public function testDowngradedHeadResponseHasNoBody(): void
    {
        $response = $this->call('HEAD', '/users/1', server: ['HTTP_API_VERSION' => '2026-01-01']);

        $response->assertOk()->assertContent('');
    }

    /**
     * Enable versioning with the versions reshaping the users and their posts.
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
            ['date' => '2026-06-01', 'changes' => [DowngradePostHeadline::class]],
            ['date' => '2027-01-01', 'changes' => [DowngradeUserFullName::class, DecodeMetaString::class]],
        ]);
    }
}
