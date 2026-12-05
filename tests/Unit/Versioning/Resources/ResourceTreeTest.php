<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Resources\PolymorphicResource;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceTree;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Reports\SalesSummaryResource;
use Tests\Fixtures\Reports\SalesSummaryRow;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for building the node tree of a serialised resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceTree::class)]
final class ResourceTreeTest extends TestCase
{
    /** @var \Tests\Fixtures\Models\User The user owning a post */
    private User $user;

    /** @var \Tests\Fixtures\Models\Post The user's post */
    private Post $post;

    /**
     * Seed a user with a post and map both to their resources.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class, Post::class => PostResource::class]);

        $this->user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        $this->post = Post::create(['user_id' => $this->user->id, 'title' => 'Hello', 'body' => 'World']);

        $this->user->load('posts');
    }

    /**
     * Test that a resource becomes a node of its class, holding the nodes of
     * its relations, and serialises as it encodes.
     *
     * @return void
     */
    public function testResourceBecomesANodeHoldingItsRelations(): void
    {
        $resource = (new UserResource($this->user))->withFields(['name', 'posts']);
        $node     = $this->build($resource);

        self::assertInstanceOf(ResourceNode::class, $node);
        self::assertSame(UserResource::class, $node->schema());

        $posts = $node->get('posts');

        self::assertIsArray($posts);
        self::assertInstanceOf(ResourceNode::class, $posts[0]);
        self::assertSame(PostResource::class, $posts[0]->schema());
        self::assertSame('Hello', $posts[0]->get('title'));
        $this->assertSerialisesAsEncoded($resource, $node);
    }

    /**
     * Test that a collection becomes the list of its members' nodes.
     *
     * @return void
     */
    public function testCollectionBecomesItsMembersNodes(): void
    {
        $other      = User::create(['name' => 'Grace', 'email' => 'grace@example.com']);
        $collection = UserResource::collection([$this->user, $other]);
        $nodes      = $this->build($collection);

        self::assertIsArray($nodes);
        self::assertSame([UserResource::class, UserResource::class], self::schemasOf($nodes));
        self::assertSame(['Ada', 'Grace'], array_map(static fn (mixed $node): mixed => $node instanceof ResourceNode ? $node->get('name') : null, $nodes));
        $this->assertSerialisesAsEncoded($collection, $nodes);
    }

    /**
     * Test that a polymorphic member takes the class its model maps to, and one
     * without a model its own.
     *
     * @return void
     */
    public function testPolymorphicMemberTakesTheClassItsModelMapsTo(): void
    {
        $feed  = PolymorphicResource::collection([$this->user, $this->post]);
        $nodes = $this->build($feed);

        self::assertIsArray($nodes);
        self::assertSame([UserResource::class, PostResource::class], self::schemasOf($nodes));
        $this->assertSerialisesAsEncoded($feed, $nodes);

        $empty = $this->build(new PolymorphicResource(null));

        self::assertInstanceOf(ResourceNode::class, $empty);
        self::assertSame(PolymorphicResource::class, $empty->schema());
        self::assertSame([], $empty->fields());
    }

    /**
     * Test that a report and a plain resource become nodes, the plain one
     * holding the node of the resource it embeds.
     *
     * @return void
     */
    public function testReportAndPlainResourcesBecomeNodes(): void
    {
        $plain = new PlainJsonResource(['author' => new UserResource($this->user), 'report' => new SalesSummaryResource(new SalesSummaryRow('2027-01', 3, '9.99'))]);
        $node  = $this->build($plain);

        self::assertInstanceOf(ResourceNode::class, $node);
        self::assertSame(PlainJsonResource::class, $node->schema());
        self::assertInstanceOf(ResourceNode::class, $node->get('author'));
        self::assertSame(UserResource::class, $node->get('author')->schema());
        self::assertInstanceOf(ResourceNode::class, $node->get('report'));
        self::assertSame(SalesSummaryResource::class, $node->get('report')->schema());
        $this->assertSerialisesAsEncoded($plain, $node);
    }

    /**
     * Test that a collection of plain values holds no nodes.
     *
     * @return void
     */
    public function testCollectionOfPlainValuesHoldsNoNodes(): void
    {
        $collection = new class (collect([$this->post])) extends ResourceCollection {};
        $nodes      = $this->build($collection);

        self::assertIsArray($nodes);
        self::assertIsArray($nodes[0]);
        self::assertSame('Hello', $nodes[0]['title']);
        self::assertSame([], ResourceTree::nodes($nodes));
        $this->assertSerialisesAsEncoded($collection, $nodes);
    }

    /**
     * Test that each resource the tree holds is resolved once.
     *
     * @return void
     */
    public function testEachResourceIsResolvedOnce(): void
    {
        $counted = new class (['n' => 1]) extends JsonResource {
            /** @var int The number of times the resource was resolved */
            public int $resolutions = 0;

            /**
             * Count the resolution.
             *
             * @param  \Illuminate\Http\Request  $request
             * @return array<string, mixed>
             */
            #[\Override]
            public function toArray(Request $request): array
            {
                $this->resolutions++;

                return ['n' => 1];
            }
        };

        $this->build(new PlainJsonResource(['first' => $counted]));

        self::assertSame(1, $counted->resolutions);
    }

    /**
     * Test that a nested resource is resolved as encoding it would, through its
     * own serialisation.
     *
     * @return void
     */
    public function testNestedResourceIsResolvedAsEncodingItWould(): void
    {
        $serialised = new class (['n' => 1]) extends JsonResource {
            /**
             * Serialise the resource differently from its array form.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public function jsonSerialize(): array
            {
                return ['n' => 2];
            }
        };

        $resource = new PlainJsonResource(['child' => $serialised]);

        $this->assertSerialisesAsEncoded($resource, $this->build($resource));
    }

    /**
     * Test that the nodes are listed each after the nodes it holds, through
     * arrays at any depth.
     *
     * @return void
     */
    public function testNodesAreListedEachAfterTheNodesItHolds(): void
    {
        $tag   = ResourceNode::make(PostResource::class);
        $post  = ResourceNode::make(PostResource::class, ['meta' => ['tags' => [$tag]]]);
        $user  = ResourceNode::make(UserResource::class, ['posts' => [$post]]);
        $other = ResourceNode::make(UserResource::class);

        self::assertSame([$tag, $post, $user, $other], ResourceTree::nodes(['data' => [$user, $other], 'meta' => ['total' => 2]]));
        self::assertSame([], ResourceTree::nodes('scalar'));
    }

    /**
     * Test that serialising keeps every value but a node as it is.
     *
     * @return void
     */
    public function testSerialisingKeepsOtherValues(): void
    {
        $date = Carbon::parse('2027-01-01');
        $user = ResourceNode::make(UserResource::class, ['name' => 'Ada']);

        self::assertSame(['data' => [['name' => 'Ada']], 'at' => $date, 'n' => 1], ResourceTree::materialise(['data' => [$user], 'at' => $date, 'n' => 1]));
    }

    /**
     * Build the tree of the resource from its own resolution.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @return array<array-key, mixed>|\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode
     */
    private function build(JsonResource $resource): array|ResourceNode
    {
        return ResourceTree::build($resource, $resource->resolve(request()));
    }

    /**
     * Return the resource class of each node.
     *
     * @param  array<array-key, mixed>  $nodes
     * @return array<array-key, string|null>
     */
    private static function schemasOf(array $nodes): array
    {
        return array_map(static fn (mixed $node): ?string => $node instanceof ResourceNode ? $node->schema() : null, $nodes);
    }

    /**
     * Assert that the tree serialises to the JSON the resource encodes to.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  mixed  $tree
     * @return void
     *
     * @throws \JsonException
     */
    private function assertSerialisesAsEncoded(JsonResource $resource, mixed $tree): void
    {
        self::assertSame(json_encode($resource, JSON_THROW_ON_ERROR), json_encode(ResourceTree::materialise($tree), JSON_THROW_ON_ERROR));
    }
}
