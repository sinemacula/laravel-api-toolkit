<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\ScriptedChange;

/**
 * Tests for downgrading the responses and errors of a versioned request.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Downgrader::class)]
final class DowngraderTest extends TestCase
{
    /** @var array{string, string} The route name and action of the operation */
    private const array OPERATION = ['users.index', 'App\Http\Controllers\UserController@index'];

    /** @var list<string> The hooks run, in order */
    private array $log = [];

    /**
     * Test that a request's downgrader is the one it carries, if any.
     *
     * @return void
     */
    public function testDowngraderIsTheOneTheRequestCarries(): void
    {
        $request    = Request::create('/users');
        $downgrader = new Downgrader([], self::OPERATION);

        self::assertNull(Downgrader::of($request));

        $request->attributes->set(Downgrader::class, $downgrader);

        self::assertSame($downgrader, Downgrader::of($request));
    }

    /**
     * Provide the changes newer than a version, and whether they reshape the
     * operation's responses.
     *
     * @return iterable<string, array{list<\SineMacula\ApiToolkit\Versioning\VersionChange>, bool}>
     */
    public static function provideScopes(): iterable
    {
        yield 'no change' => [[], false];
        yield 'another operation' => [[new ScriptedChange(['users.store'])], false];
        yield 'a resource' => [[new ScriptedChange(['users.store']), new ScriptedChange([], [UserResource::class])], true];
        yield 'the route name' => [[new ScriptedChange(['users.index'])], true];
        yield 'the action' => [[new ScriptedChange([self::OPERATION[1]])], true];
        yield 'every operation' => [[new ScriptedChange([VersionChange::EVERY_OPERATION])], true];
    }

    /**
     * Test whether the responses are reshaped, by a change listing a resource
     * or naming the operation.
     *
     * @param  list<\SineMacula\ApiToolkit\Versioning\VersionChange>  $changes
     * @param  bool  $reshapes
     * @return void
     */
    #[DataProvider('provideScopes')]
    public function testResponsesAreReshapedByAChangeInScope(array $changes, bool $reshapes): void
    {
        self::assertSame($reshapes, (new Downgrader($changes, self::OPERATION))->reshapesResponses());
    }

    /**
     * Test that the changes downgrade newest first, each running its resource
     * hook on every node, then its response hook, before the next starts.
     *
     * @return void
     */
    public function testChangesDowngradeNewestFirstEachFinishingFirst(): void
    {
        $changes = [$this->recording('newer'), $this->recording('older')];
        $body    = ['data' => [$this->user('Ada'), $this->user('Grace')]];

        $this->settle($changes, $body);

        self::assertSame([
            'newer:resource:Ada',
            'newer:resource:Grace',
            'newer:response',
            'older:resource:Ada',
            'older:resource:Grace',
            'older:response',
        ], $this->log);
    }

    /**
     * Test that a change reaches the nodes it holds before their parent, so a
     * parent sees its children as the change left them.
     *
     * @return void
     */
    public function testParentSeesItsChildrenAsTheChangeLeftThem(): void
    {
        $change = new ScriptedChange(schemaClasses: [UserResource::class, PostResource::class], onResource: function (ResourceNode $node): void {

            if ($node->schema() === PostResource::class) {
                $node->rename('title', 'headline');

                return;
            }

            $posts = $node->get('posts');

            assert(is_array($posts) && $posts[0] instanceof ResourceNode);

            $node->set('first_headline', $posts[0]->get('headline'));
        });

        $response = $this->settle([$change], ['data' => $this->user('Ada', ResourceNode::make(PostResource::class, ['title' => 'Hello']))]);

        self::assertSame(['data' => ['name' => 'Ada', 'posts' => [['headline' => 'Hello']], 'first_headline' => 'Hello']], $response->getData(true));
    }

    /**
     * Test that a node a change creates is downgraded by the older changes
     * alone.
     *
     * @return void
     */
    public function testCreatedNodeIsDowngradedByOlderChangesAlone(): void
    {
        $creating = new ScriptedChange(schemaClasses: [UserResource::class, PostResource::class], onResource: function (ResourceNode $node): void {

            $this->log[] = 'newer:' . $node->schema();

            if ($node->schema() !== UserResource::class) {
                return;
            }

            $node->set('pinned', ResourceNode::make(PostResource::class, ['title' => 'Pinned']));
        });

        $this->settle([$creating, $this->recording('older')], ['data' => $this->user('Ada')]);

        self::assertSame(['newer:' . UserResource::class, 'older:resource:Pinned', 'older:resource:Ada', 'older:response'], $this->log);
    }

    /**
     * Test that a node a newer change moves elsewhere is still downgraded by
     * the older changes listing its resource.
     *
     * @return void
     */
    public function testMovedNodeIsStillDowngradedByOlderChanges(): void
    {
        $moving = new ScriptedChange(['users.index'], onResponse: static function (VersionedResponse $response): void {

            $user = $response->get('data');

            assert($user instanceof ResourceNode);

            $response->set('included', $user->take('posts'));
        });

        $renaming = new ScriptedChange(schemaClasses: [PostResource::class], onResource: static fn (ResourceNode $node) => $node->rename('title', 'headline'));

        $response = $this->settle([$moving, $renaming], ['data' => $this->user('Ada', ResourceNode::make(PostResource::class, ['title' => 'Hello']))]);

        self::assertSame(['data' => ['name' => 'Ada'], 'included' => [['headline' => 'Hello']]], $response->getData(true));
    }

    /**
     * Test that a change reshapes the resources it lists on any operation, but
     * the responses of the operations it names alone.
     *
     * @return void
     */
    public function testResponseHookRunsOnlyOnTheOperationsTheChangeNames(): void
    {
        $change = new ScriptedChange(
            ['users.store'],
            [UserResource::class],
            function (): void {
                $this->log[] = 'resource';
            },
            function (): void {
                $this->log[] = 'response';
            },
        );

        $this->settle([$change], ['data' => $this->user('Ada')]);

        self::assertSame(['resource'], $this->log);
    }

    /**
     * Test that the downgraded status and body are written back to the
     * response, which is prepared again for the request.
     *
     * @return void
     */
    public function testDowngradeIsWrittenBackAndPreparedAgain(): void
    {
        $change = new ScriptedChange(['users.index'], onResponse: static function (VersionedResponse $response): void {
            $response->setStatus(203);
            $response->set('meta.legacy', true);
        });

        $response = $this->settle([$change], ['data' => $this->user('Ada')]);

        self::assertSame(203, $response->getStatusCode());
        self::assertSame(['data' => ['name' => 'Ada'], 'meta' => ['legacy' => true]], $response->getData(true));

        $head = $this->settle([$change], ['data' => $this->user('Ada')], Request::create('/users', 'HEAD'));

        self::assertSame(203, $head->getStatusCode());
        self::assertSame('', $head->getContent());
    }

    /**
     * Test that a node placed twice by a newer change is downgraded once by
     * each older change.
     *
     * @return void
     */
    public function testNodePlacedTwiceIsDowngradedOnce(): void
    {
        $alias = new ScriptedChange(['users.index'], onResponse: static fn (VersionedResponse $response) => $response->set('copy', $response->get('data')));

        $this->settle([$alias, $this->recording('older')], ['data' => $this->user('Ada')]);

        self::assertSame(['older:resource:Ada', 'older:response'], $this->log);
    }

    /**
     * Test that the root node of an unwrapped resource is downgraded as a node,
     * and its fields as the body of each response hook.
     *
     * @return void
     */
    public function testUnwrappedRootIsDowngradedAsANode(): void
    {
        $response   = new JsonResponse;
        $downgrader = new Downgrader([$this->recording('newer'), $this->recording('older')], self::OPERATION);

        $downgrader->defer($response, $this->user('Ada'));
        $downgrader->settle(Request::create('/users/1'), $response);

        self::assertSame(['newer:resource:Ada', 'newer:response', 'older:resource:Ada', 'older:response'], $this->log);
        self::assertSame(['name' => 'Ada', 'trail' => ['newer', 'older']], $response->getData(true));
    }

    /**
     * Test that each response hook on an unwrapped root reads the root as the
     * resource hooks left it, and that later resource hooks reach its writes.
     *
     * @return void
     */
    public function testUnwrappedRootIsReadAfterEachResourceHook(): void
    {
        $newer = new ScriptedChange(
            ['users.index'],
            [UserResource::class],
            static fn (ResourceNode $node) => $node->rename('name', 'full_name'),
            static fn (VersionedResponse $response) => $response->set('renamed', $response->has('full_name')),
        );

        $older      = new ScriptedChange(['users.store'], [UserResource::class], static fn (ResourceNode $node) => $node->rename('full_name', 'display_name'));
        $response   = new JsonResponse;
        $downgrader = new Downgrader([$newer, $older], self::OPERATION);

        $downgrader->defer($response, $this->user('Ada'));
        $downgrader->settle(Request::create('/users/1'), $response);

        self::assertSame(['display_name' => 'Ada', 'renamed' => true], $response->getData(true));
    }

    /**
     * Test that the downgraded response keeps the data it was built from.
     *
     * @return void
     */
    public function testDowngradeKeepsTheOriginalData(): void
    {
        $model      = new \stdClass;
        $response   = new JsonResponse;
        $downgrader = new Downgrader([$this->recording('only')], self::OPERATION);

        $response->original = $model;

        $downgrader->defer($response, ['data' => $this->user('Ada')]);
        $downgrader->settle(Request::create('/users'), $response);

        self::assertSame(['data' => ['name' => 'Ada'], 'trail' => ['only']], $response->getData(true));
        self::assertSame($model, $response->original);
    }

    /**
     * Test that a held response is downgraded once, however often it is
     * settled.
     *
     * @return void
     */
    public function testHeldResponseIsDowngradedOnce(): void
    {
        $request    = Request::create('/users');
        $response   = new JsonResponse;
        $downgrader = new Downgrader([$this->recording('only')], self::OPERATION);

        $downgrader->defer($response, ['data' => $this->user('Ada')]);
        $downgrader->settle($request, $response);
        $downgrader->settle($request, $response);

        self::assertSame(['only:resource:Ada', 'only:response'], $this->log);
    }

    /**
     * Test that a response the downgrader does not hold is left alone.
     *
     * @return void
     */
    public function testResponseNotHeldIsLeftAlone(): void
    {
        $request    = Request::create('/users');
        $json       = new JsonResponse(['data' => ['name' => 'Ada']]);
        $plain      = new Response('plain');
        $downgrader = new Downgrader([$this->recording('only')], self::OPERATION);

        $downgrader->defer(new JsonResponse, ['data' => []]);
        $downgrader->settle($request, $json);
        $downgrader->settle($request, $plain);

        self::assertSame([], $this->log);
        self::assertSame('{"data":{"name":"Ada"}}', $json->getContent());
        self::assertSame('plain', $plain->getContent());
    }

    /**
     * Test that an error is downgraded newest first by each change naming the
     * operation, its error hook then its response hook.
     *
     * @return void
     */
    public function testErrorIsDowngradedByTheErrorThenTheResponseHookOfEachChange(): void
    {
        $response   = new JsonResponse(['error' => ['status' => 422]], 422);
        $downgrader = new Downgrader([$this->recording('newer'), $this->outOfScope(), $this->recording('older')], self::OPERATION);

        $downgrader->downgradeError($response, ['error' => ['status' => 422, 'meta' => (object) ['name' => ['Required.']]]]);

        self::assertSame(['newer:error', 'newer:response', 'older:error', 'older:response'], $this->log);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => ['status' => 400, 'meta' => ['full_name' => ['Required.']]], 'trail' => ['newer', 'older']], $response->getData(true));
    }

    /**
     * Test that a response hook reads and writes an error's meta by dot path,
     * the meta still encoded as an object.
     *
     * @return void
     */
    public function testErrorMetaIsReachedByDotPathAndEncodedAsAnObject(): void
    {
        $response = new JsonResponse(['error' => ['status' => 422]], 422);
        $change   = new ScriptedChange(['users.index'], onResponse: static function (VersionedResponse $response): void {
            $response->set('error.meta', [$response->get('error.meta.name.0')]);
        });

        (new Downgrader([$change], self::OPERATION))->downgradeError($response, ['error' => ['status' => 422, 'meta' => (object) ['name' => ['Required.']]]]);

        self::assertSame('{"error":{"status":422,"meta":{"0":"Required."}}}', $response->getContent());
    }

    /**
     * Test that an error without meta is encoded as it was rendered.
     *
     * @return void
     */
    public function testErrorWithoutMetaIsEncodedAsRendered(): void
    {
        $response = new JsonResponse(['error' => ['status' => 404]], 404);

        (new Downgrader([$this->recording('only')], self::OPERATION))->downgradeError($response, ['error' => ['status' => 404]]);

        self::assertSame('{"error":{"status":400},"trail":["only"]}', $response->getContent());
    }

    /**
     * Test that the field errors of a precognitive response run through the
     * error hooks alone.
     *
     * @return void
     */
    public function testFieldErrorsRunThroughTheErrorHooksAlone(): void
    {
        $response   = new JsonResponse(['message' => 'Invalid.', 'errors' => ['name' => ['Required.']]], 422);
        $downgrader = new Downgrader([$this->recording('newer'), $this->outOfScope(), $this->recording('older')], self::OPERATION);

        $errors = $downgrader->downgradeFieldErrors($response, ['error' => ['status' => 422, 'meta' => (object) ['name' => ['Required.']]]]);

        self::assertSame(['full_name' => ['Required.']], $errors);
        self::assertSame(['newer:error', 'older:error'], $this->log);
        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * Hold the response of the given body and settle it through the changes.
     *
     * @param  list<\SineMacula\ApiToolkit\Versioning\VersionChange>  $changes
     * @param  array<string, mixed>  $body
     * @param  \Illuminate\Http\Request|null  $request
     * @return \Illuminate\Http\JsonResponse
     */
    private function settle(array $changes, array $body, ?Request $request = null): JsonResponse
    {
        $request ??= Request::create('/users');
        $response   = new JsonResponse(['stale' => true]);
        $downgrader = new Downgrader($changes, self::OPERATION);

        $downgrader->defer($response, $body);
        $downgrader->settle($request, $response);

        return $response;
    }

    /**
     * Build a user node holding the given posts.
     *
     * @param  string  $name
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  ...$posts
     * @return \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode
     */
    private function user(string $name, ResourceNode ...$posts): ResourceNode
    {
        return ResourceNode::make(UserResource::class, $posts === [] ? ['name' => $name] : ['name' => $name, 'posts' => $posts]);
    }

    /**
     * Build a change to another operation that logs its error hook.
     *
     * @return \Tests\Fixtures\Versioning\ScriptedChange
     */
    private function outOfScope(): ScriptedChange
    {
        return new ScriptedChange(['users.store'], onError: function (): void {
            $this->log[] = 'other';
        });
    }

    /**
     * Build a change to the operation that logs each hook it runs, and
     * downgrades a validation error the way older versions rendered it.
     *
     * @param  string  $label
     * @return \Tests\Fixtures\Versioning\ScriptedChange
     */
    private function recording(string $label): ScriptedChange
    {
        return new ScriptedChange(
            ['users.index'],
            [UserResource::class, PostResource::class],
            function (ResourceNode $node) use ($label): void {
                $name = $node->get('name') ?? $node->get('title');

                $this->log[] = $label . ':resource:' . (is_string($name) ? $name : '');
            },
            function (VersionedResponse $response) use ($label): void {
                $this->log[] = $label . ':response';

                $response->set('trail', [...(array) $response->get('trail', []), $label]);
            },
            function (VersionedError $error) use ($label): void {
                $this->log[] = $label . ':error';

                $meta = $error->meta();

                $error->setStatus(400);
                $error->setMeta(array_key_exists('name', $meta) ? ['full_name' => $meta['name']] : $meta);
            },
        );
    }
}
