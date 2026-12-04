<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Resources;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\Resources\TreeResourceResponse;
use Tests\Concerns\CreatesDocumentTables;
use Tests\Fixtures\Models\Document;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\DocumentResource;
use Tests\Fixtures\Resources\PlainJsonResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the response of a resource held as a node tree until the request's
 * version downgrades it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TreeResourceResponse::class)]
final class TreeResourceResponseTest extends TestCase
{
    use CreatesDocumentTables;

    /**
     * Test that an item responds as its standard response does, with its
     * status, entity tag and original model.
     *
     * @return void
     */
    public function testItemRespondsAsItsStandardResponse(): void
    {
        $document = Document::create(['title' => 'Draft']);
        $resource = (new DocumentResource($document))->additional(['meta' => ['draft' => true]]);
        $response = (new TreeResourceResponse($resource))->toResponse($this->request());

        $this->assertRespondsAsStandard($resource, $response);
        self::assertSame(201, $response->getStatusCode());
        self::assertTrue($response->headers->has('ETag'));
        self::assertSame($document, $response->original);
    }

    /**
     * Test that a page responds as its standard response does, with its
     * envelope, total and original models.
     *
     * @return void
     */
    public function testPageRespondsAsItsStandardResponse(): void
    {
        User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
        User::create(['name' => 'Grace', 'email' => 'grace@example.com']);

        $collection = new ApiResourceCollection(User::query()->orderBy('id')->paginate(1), UserResource::class);
        $response   = (new TreeResourceResponse($collection))->toResponse($this->request());

        $this->assertRespondsAsStandard($collection, $response);
        self::assertSame('2', $response->headers->get('Total-Count'));
    }

    /**
     * Test that the data is wrapped as the standard response wraps it, under
     * the resource's own key, or under data for extra keys without one.
     *
     * @return void
     */
    public function testDataIsWrappedAsTheStandardResponseWrapsIt(): void
    {
        $keyed = new class (['n' => 1]) extends JsonResource {
            /** @var string|null The key the data is wrapped under */
            public static $wrap = 'item';
        };

        $unkeyed = new class (['n' => 1]) extends JsonResource {
            /** @var string|null The key the data is wrapped under */
            public static $wrap;
        };

        $unkeyed->additional(['meta' => ['draft' => true]]);

        $this->assertRespondsAsStandard($keyed, (new TreeResourceResponse($keyed))->toResponse($this->request()));
        $this->assertRespondsAsStandard($unkeyed, (new TreeResourceResponse($unkeyed))->toResponse($this->request()));
        self::assertSame('{"data":{"n":1},"meta":{"draft":true}}', (new TreeResourceResponse($unkeyed))->toResponse($this->request())->getContent());
    }

    /**
     * Test that extra data under the wrapper key merges into the resource's
     * node, as the standard response merges it into the data.
     *
     * @return void
     */
    public function testExtraDataUnderTheWrapperMergesIntoTheNode(): void
    {
        $user     = (new UserResource(User::create(['name' => 'Ada', 'email' => 'ada@example.com'])))->additional(['data' => ['extra' => 1]]);
        $request  = $this->request();
        $response = $this->held($request, $user, UserResource::class);

        $this->assertRespondsAsStandard($user, $response);

        Downgrader::of($request)?->settle($request, $response);

        $body = $response->getData(true);

        self::assertSame(['Ada', 1, true], [data_get($body, 'data.full_name'), data_get($body, 'data.extra'), data_get($body, 'legacy')]);
    }

    /**
     * Test that a response whose data is not wrapped holds its resource as the
     * root node, which the request's changes still downgrade.
     *
     * @return void
     */
    public function testUnwrappedDataIsHeldAsTheRootNode(): void
    {
        $resource = new PlainJsonResource(['data' => 1, 'name' => 'Ada']);
        $request  = $this->request();
        $response = $this->held($request, $resource, PlainJsonResource::class);

        $this->assertRespondsAsStandard($resource, $response);

        Downgrader::of($request)?->settle($request, $response);

        self::assertSame('{"data":1,"full_name":"Ada","legacy":true}', $response->getContent());
    }

    /**
     * Test that the response is held for the request's downgrader, which
     * downgrades it from the tree.
     *
     * @return void
     */
    public function testResponseIsHeldForTheRequestsDowngrader(): void
    {
        $user       = new UserResource(User::create(['name' => 'Ada', 'email' => 'ada@example.com']));
        $request    = $this->request();
        $change     = new ScriptedChange(schemaClasses: [UserResource::class], onResource: static fn (ResourceNode $node) => $node->rename('name', 'full_name'));
        $downgrader = new Downgrader([$change], ['users.show', 'UserController@show']);
        $unheld     = (new TreeResourceResponse($user))->toResponse($request);

        $request->attributes->set(Downgrader::class, $downgrader);

        $held = (new TreeResourceResponse($user))->toResponse($request);

        self::assertSame('Ada', data_get($held->getData(true), 'data.name'));

        $downgrader->settle($request, $unheld);
        $downgrader->settle($request, $held);

        self::assertSame('Ada', data_get($unheld->getData(true), 'data.name'));
        self::assertSame('Ada', data_get($held->getData(true), 'data.full_name'));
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
     * Assert that the response matches the resource's standard response.
     *
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  \Illuminate\Http\JsonResponse  $response
     * @return void
     */
    private function assertRespondsAsStandard(JsonResource $resource, JsonResponse $response): void
    {
        $standard = $resource->toResponse($this->request());

        self::assertInstanceOf(JsonResponse::class, $standard);
        self::assertSame($standard->getContent(), $response->getContent());
        self::assertSame($standard->getStatusCode(), $response->getStatusCode());
        self::assertSame(Arr::except($standard->headers->all(), ['date']), Arr::except($response->headers->all(), ['date']));
        self::assertEquals($standard->original, $response->original);
    }

    /**
     * Build the response of the resource for a request whose one change renames
     * the name of the given resource and marks the body legacy.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Http\Resources\Json\JsonResource  $resource
     * @param  class-string  $schema
     * @return \Illuminate\Http\JsonResponse
     */
    private function held(Request $request, JsonResource $resource, string $schema): JsonResponse
    {
        $change = new ScriptedChange(
            ['users.show'],
            [$schema],
            static fn (ResourceNode $node) => $node->rename('name', 'full_name'),
            static fn (VersionedResponse $response) => $response->set('legacy', true),
        );

        $request->attributes->set(Downgrader::class, new Downgrader([$change], ['users.show', 'UserController@show']));

        return (new TreeResourceResponse($resource))->toResponse($request);
    }

    /**
     * Build a request for the resource.
     *
     * @return \Illuminate\Http\Request
     */
    private function request(): Request
    {
        return Request::create('/documents');
    }
}
