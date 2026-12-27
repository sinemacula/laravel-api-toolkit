<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources\Batching;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use SineMacula\ApiToolkit\Facades\ApiQuery;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;
use SineMacula\ApiToolkit\Http\Resources\Concerns\RendersBatchedFields;
use SineMacula\ApiToolkit\Http\Resources\PolymorphicCollection;
use SineMacula\ApiToolkit\Http\Resources\PolymorphicResource;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceTree;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\BatchedPostResource;
use Tests\Fixtures\Resources\BatchedUserResource;
use Tests\Fixtures\Support\RecordedBatches;
use Tests\TestCase;

/**
 * Tests that batched fields load once for everything one response renders.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(BatchPreparation::class)]
#[CoversClass(ApiResource::class)]
#[CoversClass(ApiResourceCollection::class)]
#[CoversClass(PolymorphicCollection::class)]
#[CoversClass(PolymorphicResource::class)]
#[CoversTrait(RendersBatchedFields::class)]
final class BatchPreparationTest extends TestCase
{
    /** @var \Tests\Fixtures\Models\User A user with three posts */
    private User $alice;

    /** @var \Tests\Fixtures\Models\User A user with one post */
    private User $bob;

    /** @var \Tests\Fixtures\Models\User A user with no posts */
    private User $cara;

    /**
     * Set up each test with users, posts and the values to load.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.resources.resource_map', [User::class => BatchedUserResource::class, Post::class => BatchedPostResource::class]);

        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $this->bob   = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
        $this->cara  = User::create(['name' => 'Cara', 'email' => 'cara@example.com']);

        foreach ([$this->alice, $this->alice, $this->alice, $this->bob] as $index => $user) {
            Post::create(['user_id' => $user->id, 'title' => 'Post ' . ($index + 1), 'body' => 'Body']);
        }

        RecordedBatches::reset([
            'presence' => [$this->alice->id => (object) ['status' => 'online'], $this->bob->id => (object) ['status' => 'away'], 999 => (object) ['status' => 'unknown']],
            'sessions' => [$this->alice->id => ['b' => (object) ['status' => 'web'], 'a' => (object) ['status' => 'ios']]],
            'score'    => [$this->alice->id => 4, $this->bob->id => 'none'],
            'secret'   => [$this->alice->id => 'a', $this->bob->id => 'b', $this->cara->id => 'c'],
            'views'    => [1 => 10, 2 => 20, 3 => 30, 4 => 40],
        ]);
    }

    /**
     * Test that a page loads each selected field once and no other field.
     *
     * @return void
     */
    public function testAPageLoadsEachSelectedFieldOnce(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()), ['batched_users' => 'id,presence']);

        self::assertSame([['status' => 'online'], ['status' => 'away'], null], array_map(self::withoutType(...), array_column($data, 'presence')));
        self::assertSame([[$this->alice->id, $this->bob->id, $this->cara->id]], RecordedBatches::calls('presence'));
        self::assertSame([], RecordedBatches::calls('score'));
    }

    /**
     * Test that a list renders in order as a JSON list, in calls bounded by the
     * batch size, and is empty for a model without one.
     *
     * @return void
     */
    public function testAListLoadsInBoundedBatches(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()), ['batched_users' => 'sessions']);

        self::assertSame(['web', 'ios'], array_column((array) $data[0]['sessions'], 'status'));
        self::assertSame([], $data[2]['sessions']);
        self::assertSame([[$this->alice->id, $this->bob->id], [$this->cara->id]], RecordedBatches::calls('sessions'));
    }

    /**
     * Test that a transformer reads the loaded value, and that no value and one
     * transformed to null both render the empty value under the alias.
     *
     * @return void
     */
    public function testTransformsTheLoadedValueAndRendersTheEmptyOne(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()), ['batched_users' => 'rating']);

        self::assertSame([40, 0, 0], array_column($data, 'rating'));
    }

    /**
     * Test that a model a row guard hides never reaches the loader.
     *
     * @return void
     */
    public function testAHiddenRowIsNotLoaded(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()), ['batched_users' => 'id,secret']);

        self::assertSame(['a', null, 'c'], array_map(static fn (array $row): mixed => $row['secret'] ?? null, $data));
        self::assertArrayNotHasKey('secret', $data[1]);
        self::assertSame([[$this->alice->id, $this->cara->id]], RecordedBatches::calls('secret'));
    }

    /**
     * Test that a field hidden from the caller calls no loader.
     *
     * @return void
     */
    public function testAFieldHiddenFromTheCallerCallsNoLoader(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()), ['batched_users' => 'id,secret'], ['hide' => '1']);

        self::assertArrayNotHasKey('secret', $data[0]);
        self::assertSame([], RecordedBatches::calls('secret'));
    }

    /**
     * Test that a nested field loads once for every parent, leaving out the
     * rows a limit cuts and naming the relation it cut.
     *
     * @return void
     */
    public function testANestedFieldLoadsOnceWithoutTheRowsALimitCuts(): void
    {
        $data = $this->rows(BatchedUserResource::collection($this->users()->load('posts')), ['batched_users' => 'posts,presence', 'batched_posts' => 'views']);

        self::assertSame([10, 20], array_column((array) $data[0]['posts'], 'views'));
        self::assertSame(['posts'], $data[0]['_truncated']);
        self::assertSame([40], array_column((array) $data[1]['posts'], 'views'));
        self::assertArrayNotHasKey('_truncated', $data[1]);
        self::assertSame([[1, 2, 4]], RecordedBatches::calls('views'));
    }

    /**
     * Test that a model met many times is loaded once and renders everywhere.
     *
     * @return void
     */
    public function testARepeatedModelLoadsOnce(): void
    {
        $data = $this->rows(BatchedPostResource::collection(Post::query()->with('user')->get()), ['batched_posts' => 'user', 'batched_users' => 'presence']);

        self::assertSame(['online', 'online', 'online', 'away'], array_column(array_column(array_column($data, 'user'), 'presence'), 'status'));
        self::assertSame([[$this->alice->id, $this->bob->id]], RecordedBatches::calls('presence'));
    }

    /**
     * Test that a single resource loads for itself and what it embeds.
     *
     * @return void
     */
    public function testASingleResourceLoadsItsOwnFields(): void
    {
        $data = $this->render(new BatchedUserResource($this->alice->load('posts')), ['batched_users' => 'presence,posts', 'batched_posts' => 'views']);

        self::assertSame(['status' => 'online'], self::withoutType($data['presence']));
        self::assertSame([[1, 2]], RecordedBatches::calls('views'));
    }

    /**
     * Test that a polymorphic feed loads a field once across its rows.
     *
     * @return void
     */
    public function testAPolymorphicFeedLoadsAFieldOnce(): void
    {
        $post = Post::query()->firstOrFail();
        $feed = PolymorphicResource::collection(collect([$this->alice, $post, $this->bob]));

        $data = $this->rows($feed, ['batched_users' => 'presence', 'batched_posts' => 'views']);

        self::assertSame(['batched_users', 'batched_posts', 'batched_users'], array_column($data, '_type'));
        self::assertSame([[$this->alice->id, $this->bob->id]], RecordedBatches::calls('presence'));
        self::assertSame([[$post->id]], RecordedBatches::calls('views'));
    }

    /**
     * Test that a missing related model or feed item renders null beside those
     * that load.
     *
     * @return void
     */
    public function testAMissingModelRendersNull(): void
    {
        $orphan = Post::query()->firstOrFail()->setRelation('user', null);
        $feed   = PolymorphicResource::collection([$this->alice, null]);

        $data = $this->render(new BatchedPostResource($orphan), ['batched_posts' => 'user,views']);

        self::assertNull($data['user']);
        self::assertSame(10, $data['views']);
        self::assertCount(1, RecordedBatches::calls('views'));
        self::assertSame(['online', null], array_map(static fn (mixed $row): mixed => data_get($row, 'presence.status'), $this->render($feed, ['batched_users' => 'presence'])));
        self::assertSame([[$this->alice->id]], RecordedBatches::calls('presence'));
    }

    /**
     * Test that each outermost render loads afresh, and that encoding the same
     * resolved data twice does not.
     *
     * @return void
     */
    public function testEachOutermostRenderLoadsAfresh(): void
    {
        ApiQuery::parse($request = $this->request(['batched_users' => 'posts,presence', 'batched_posts' => 'views']));

        $collection = BatchedUserResource::collection($this->users()->load('posts'));
        $resolved   = $collection->resolve($request);

        self::assertSame(json_encode($resolved), json_encode($resolved));
        self::assertCount(1, RecordedBatches::calls('views'));

        $collection->resolve($request);

        self::assertCount(2, RecordedBatches::calls('presence'));
    }

    /**
     * Test that a prepared child given another selection loads for itself.
     *
     * @return void
     */
    public function testAPreparedChildReselectedLoadsForItself(): void
    {
        ApiQuery::parse($request = $this->request(['batched_users' => 'posts', 'batched_posts' => 'title']));

        $posts = (new BatchedUserResource($this->alice->load('posts')))->resolve($request)['posts'];

        self::assertInstanceOf(ApiResourceCollection::class, $posts);
        self::assertSame([], RecordedBatches::calls('views'));

        $rows = $posts->withFields(['views'])->resolve($request);

        self::assertSame([10, 20], array_column($rows, 'views'));
    }

    /**
     * Test that a downgraded response holds the batched values.
     *
     * @return void
     */
    public function testAResourceTreeHoldsTheBatchedValues(): void
    {
        ApiQuery::parse($request = $this->request(['batched_users' => 'presence,posts', 'batched_posts' => 'views']));

        $collection = BatchedUserResource::collection($this->users()->load('posts'));
        $resolved   = $collection->resolve($request);
        $tree       = ResourceTree::materialise(ResourceTree::build($collection, $resolved));

        self::assertSame(json_encode($resolved), json_encode($tree));
        self::assertCount(1, RecordedBatches::calls('views'));
    }

    /**
     * Test that a model without a key is refused.
     *
     * @return void
     */
    public function testRefusesAModelWithoutAKey(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('Batched field "presence" of %s needs a model with an integer or string key.', BatchedUserResource::class));

        (new BatchedUserResource(new User, included: ['presence']))->resolve();
    }

    /**
     * Test that a failed preparation reaches the caller and leaves the next
     * render unaffected.
     *
     * @return void
     */
    public function testAFailedLoadLeavesNothingBehind(): void
    {
        RecordedBatches::reset(['score' => [$this->alice->id => 1]]);

        $resource = (new BatchedUserResource($this->alice))->withFields(['rating']);
        $broken   = new BatchedUserResource(new User, included: ['presence']);

        $this->assertThrows(fn () => BatchPreparation::resolve([$resource, $broken], $this->request()), \LogicException::class);
        self::assertSame(10, $resource->resolve()['rating']);
    }

    /**
     * Test that a resource without a model renders no batched field.
     *
     * @return void
     */
    public function testAResourceWithoutAModelRendersNoBatchedField(): void
    {
        self::assertSame(['_type' => 'batched_users'], (new BatchedUserResource(null, included: ['presence']))->resolve());
    }

    /**
     * Test that export rows share their batched loads.
     *
     * @return void
     */
    public function testExportRowsShareTheirLoads(): void
    {
        $rows = BatchedUserResource::resolveExportRows([
            new BatchedUserResource($this->alice, included: ['rating']),
            new BatchedUserResource($this->cara, included: ['rating']),
        ], $this->request());

        self::assertSame([40, 0], array_column($rows, 'rating'));
        self::assertCount(1, RecordedBatches::calls('score'));
    }

    /**
     * Return the seeded users in order.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \Tests\Fixtures\Models\User>
     */
    private function users(): Collection
    {
        return User::query()->get();
    }

    /**
     * Build a request selecting the given fields.
     *
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $query
     * @return \Illuminate\Http\Request
     */
    private function request(array $fields = [], array $query = []): Request
    {
        return Request::create('/', 'GET', ['fields' => $fields, ...$query]);
    }

    /**
     * Render a collection to the rows its JSON holds.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $collection
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(JsonResource $collection, array $fields, array $query = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->render($collection, $fields, $query);
    }

    /**
     * Render a resource to the data its JSON holds.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $query
     * @return array<array-key, mixed>
     */
    private function render(JsonResource $resource, array $fields, array $query = []): array
    {
        ApiQuery::parse($request = $this->request($fields, $query));

        return (array) json_decode((string) json_encode($resource->resolve($request)), true);
    }

    /**
     * Drop the type discriminator from a rendered value.
     *
     * @param  mixed  $value
     * @return mixed
     */
    private static function withoutType(mixed $value): mixed
    {
        return is_array($value) ? array_diff_key($value, ['_type' => true]) : $value;
    }
}
