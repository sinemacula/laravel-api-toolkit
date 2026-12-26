<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources\Concerns;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;
use SineMacula\ApiToolkit\Http\Resources\Concerns\RendersBatchedFields;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\BatchedUserResource;
use Tests\Fixtures\Resources\PresenceResource;
use Tests\Fixtures\Support\RecordedBatches;
use Tests\TestCase;

/**
 * Tests for how a resource settles and renders its own batched fields.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversTrait(RendersBatchedFields::class)]
final class RendersBatchedFieldsTest extends TestCase
{
    /**
     * Test that a value renders through the resource its field names, alone or
     * as a list.
     *
     * @return void
     */
    public function testAValueRendersThroughItsResource(): void
    {
        $user = $this->user();

        RecordedBatches::reset(['presence' => [$user->id => (object) ['status' => 'online']], 'sessions' => [$user->id => [(object) ['status' => 'web']]]]);

        $data = (new BatchedUserResource($user, included: ['presence', 'sessions']))->resolve(Request::create('/'));

        self::assertInstanceOf(PresenceResource::class, $data['presence']);
        self::assertInstanceOf(ApiResourceCollection::class, $data['sessions']);
        self::assertSame('online', $data['presence']->resolve()['status']);
    }

    /**
     * Test that a prepared resource renders what was settled without loading
     * again, until it is released.
     *
     * @return void
     */
    public function testAPreparedResourceLoadsAgainOnlyOnceReleased(): void
    {
        $user = $this->user();

        RecordedBatches::reset(['score' => [$user->id => 1]]);

        $resource    = new BatchedUserResource($user, included: ['rating']);
        $preparation = new BatchPreparation(null);

        $resource->prepareBatchedFields($preparation);
        $preparation->load();

        RecordedBatches::reset(['score' => [$user->id => 2]]);

        self::assertSame(10, $resource->resolve()['rating']);
        self::assertSame([], RecordedBatches::calls('score'));

        $resource->releaseBatchedFields();

        self::assertSame(20, $resource->resolve()['rating']);
        self::assertSame([[$user->id]], RecordedBatches::calls('score'));
    }

    /**
     * Provide each way to change what a resource renders.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Http\Resources\ApiResource): \SineMacula\ApiToolkit\Http\Resources\ApiResource}>
     */
    public static function resourceChanges(): iterable
    {
        yield 'fields' => [static fn (ApiResource $resource): ApiResource => $resource->withFields(['rating'])];
        yield 'exclusions' => [static fn (ApiResource $resource): ApiResource => $resource->withoutFields(['name'])];
        yield 'all' => [static fn (ApiResource $resource): ApiResource => $resource->withAll()];
    }

    /**
     * Test that changing what a prepared resource renders makes it load for the
     * new selection.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Http\Resources\ApiResource): \SineMacula\ApiToolkit\Http\Resources\ApiResource  $change
     * @return void
     */
    #[DataProvider('resourceChanges')]
    public function testChangingAPreparedResourceReleasesIt(\Closure $change): void
    {
        $user        = $this->user();
        $preparation = new BatchPreparation(null);
        $resource    = new BatchedUserResource($user, included: ['rating']);

        RecordedBatches::reset(['score' => [$user->id => 1]]);

        $resource->prepareBatchedFields($preparation);
        $preparation->load();

        RecordedBatches::reset(['score' => [$user->id => 2]]);

        self::assertSame(20, data_get($change($resource)->resolve(Request::create('/')), 'rating'));
    }

    /**
     * Provide each way to change what a collection renders.
     *
     * @return iterable<string, array{\Closure(\SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection): \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection}>
     */
    public static function collectionChanges(): iterable
    {
        yield 'fields' => [static fn (ApiResourceCollection $collection): ApiResourceCollection => $collection->withFields(['rating'])];
        yield 'exclusions' => [static fn (ApiResourceCollection $collection): ApiResourceCollection => $collection->withoutFields(['name'])];
        yield 'pivot' => [static fn (ApiResourceCollection $collection): ApiResourceCollection => $collection->withPivot('pivot', ['role'])];
    }

    /**
     * Test that changing what a prepared collection renders makes it load for
     * the new selection.
     *
     * @param  \Closure(\SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection): \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection  $change
     * @return void
     */
    #[DataProvider('collectionChanges')]
    public function testChangingAPreparedCollectionReleasesIt(\Closure $change): void
    {
        $user        = $this->user();
        $preparation = new BatchPreparation(null);
        $collection  = (new ApiResourceCollection([$user], BatchedUserResource::class))->withFields(['rating']);

        RecordedBatches::reset(['score' => [$user->id => 1]]);

        $collection->prepareBatchedFields($preparation);
        $preparation->load();

        RecordedBatches::reset(['score' => [$user->id => 2]]);

        self::assertSame(20, data_get($change($collection)->resolve(Request::create('/')), '0.rating'));
    }

    /**
     * Create a user.
     *
     * @return \Tests\Fixtures\Models\User
     */
    private function user(): User
    {
        return User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    }
}
