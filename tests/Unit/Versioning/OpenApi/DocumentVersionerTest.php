<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\OpenApi;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\RoutePathForm;
use SineMacula\ApiToolkit\Versioning\Contracts\ResolvesPinnedApiVersion;
use SineMacula\ApiToolkit\Versioning\OpenApi\DocumentVersioner;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Controllers\TestingController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\DowngradeUserFullName;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\Fixtures\Versioning\RenameUserFullName;
use Tests\Fixtures\Versioning\RenameUserName;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for fitting an OpenAPI document to an API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DocumentVersioner::class)]
final class DocumentVersionerTest extends TestCase
{
    /** @var array<string, mixed> A server error answering with its example */
    private const array SERVER_ERROR = [
        'description' => 'An unexpected server error occurred.',
        'content'     => ['application/json' => [
            'schema'   => ['$ref' => '#/components/schemas/Error10001'],
            'examples' => ['Error10001' => ['$ref' => '#/components/examples/Error10001']],
        ]],
    ];

    /** @var list<string> The names each document hook saw the user schema's properties under */
    private array $seen = [];

    /**
     * Publish a deprecated version, a version removing the legacy reports, one
     * renaming the user's name, and a staged one, all listed in the document.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('api-toolkit.openapi.api_versions', true);
        Config::set('api-toolkit.versioning.versions', [
            ['date' => '2025-06-01', 'retired' => true],
            ['date' => '2026-01-01', 'deprecated_at' => '2027-01-01', 'sunset_at' => '2027-12-01', 'guide' => 'https://example.com/migrating'],
            ['date' => '2026-06-01', 'changes' => [RemoveLegacyReports::class, ScriptedChange::class]],
            ['date' => '2027-01-01', 'changes' => [DowngradeUserFullName::class, RenameUserFullName::class], 'guide' => 'https://example.com/2027'],
            ['date' => '2028-01-01', 'changes' => [RenameUserName::class]],
        ]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: function (VersionedDocument $document): void {
            $this->seen[] = implode(',', array_keys((array) ((array) ((array) $document->toArray()['components'])['schemas'])['FilterableUser']['properties']));

            $document->operation('users.index', static fn (array $operation): array => [...$operation, 'deprecated' => true]);
            $document->operation(PathFixtureController::class . '@index', static fn (array $operation): array => [...$operation, 'summary' => 'Users']);
        }));
    }

    /**
     * Test that an operation is served until a change at or before the version
     * removes it, by route name or Controller@action, while a route negotiating
     * no version is always served.
     *
     * @return void
     */
    public function testRemovedOperationsAreNotServedFromTheirVersion(): void
    {
        $prefixed = '\\' . TestingController::class . '@legacy';
        $routes   = [
            $this->documented('/users', [PathFixtureController::class, 'index'], 'users.index'),
            $this->documented('/reports/legacy', static fn (): string => 'legacy', 'reports.legacy'),
            $this->documented('/reports/archive', [TestingController::class, 'legacy']),
            $this->documented('/reports/old', ['uses' => $prefixed, 'controller' => $prefixed]),
            $this->documented('/users/{user}', [PathFixtureController::class, 'show'], 'users.show'),
            $this->documented('/web/reports/legacy', [TestingController::class, 'legacy'], 'web.reports.legacy', ['web']),
        ];

        self::assertSame($routes, $this->versioner('2026-01-01')->served($routes));
        self::assertSame([$routes[0], $routes[4], $routes[5]], $this->versioner('2026-06-01')->served($routes));
        self::assertSame([$routes[0], $routes[4], $routes[5]], $this->versioner('2027-01-01')->served($routes));
    }

    /**
     * Test that a webhook is sent from the version it is sent since until a
     * change at or before the version removes it by name.
     *
     * @return void
     */
    public function testWebhooksAreSentFromTheirVersionUntilRemoved(): void
    {
        $updated = self::webhook('user.updated');
        $legacy  = self::webhook('reports.legacy');
        $sent    = self::webhook('invoice.sent', '2026-06-01');
        $paid    = self::webhook('invoice.paid', '2027-01-01');

        $webhooks = [$updated, $legacy, $sent, $paid];

        self::assertSame([$updated, $legacy], $this->versioner('2026-01-01')->servedWebhooks($webhooks));
        self::assertSame([$updated, $sent], $this->versioner('2026-06-01')->servedWebhooks($webhooks));
        self::assertSame([$updated, $sent, $paid], $this->versioner('2027-01-01')->servedWebhooks($webhooks));
    }

    /**
     * Test that a newer change's document hook finds a webhook by its name,
     * reshaping it and removing its examples.
     *
     * @return void
     */
    public function testNewerChangesDowngradeAWebhookByItsName(): void
    {
        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: static function (VersionedDocument $document): void {
            $document->operation('user.updated', static fn (array $operation): array => [...$operation, 'summary' => 'A user changed']);
            $document->removeExamples('user.updated');
        }));

        $media     = ['schema' => ['type' => 'object'], 'examples' => ['default' => ['value' => []]]];
        $responses = ['2XX' => ['description' => 'Accepted.']];
        $document  = [
            'webhooks'   => ['user.updated' => ['post' => ['requestBody' => ['content' => ['application/json' => $media]], 'responses' => $responses]]],
            'components' => ['schemas' => ['FilterableUser' => ['properties' => ['id' => [], 'name' => []], 'required' => ['id', 'name']]]],
        ];

        self::assertSame(
            ['user.updated' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'responses'   => ['2XX' => ['description' => 'Accepted.']],
                'summary'     => 'A user changed',
            ]]],
            $this->versioner('2026-01-01')->downgrade($document, [], [self::webhook('user.updated')])['webhooks'],
        );
        self::assertSame($document['webhooks'], $this->versioner('2026-01-01')->downgrade($document, [])['webhooks']);
    }

    /**
     * Test that a change naming a webhook concerns the audiences sending it and
     * lists it among its endpoints.
     *
     * @return void
     */
    public function testChangeNamingAWebhookConcernsTheAudiencesSendingIt(): void
    {
        $this->app?->instance(ScriptedChange::class, new ScriptedChange(['user.updated']));

        $routes = new DocumentedRoutes(['public' => [], 'internal' => []], false, ['public' => [self::webhook('user.updated')]]);
        $notes  = function (string $audience) use ($routes): array {
            $changes = $this->versioner('2027-01-01')->describe(['components' => ['schemas' => []]], $routes, $audience)['x-api-versions'][2]['changes'];

            self::assertIsArray($changes);

            return array_map(static fn (mixed $note): array => array_intersect_key((array) $note, ['title' => true, 'endpoints' => true]), $changes);
        };

        self::assertSame([['title' => 'A change scripted by the test.', 'endpoints' => ['POST user.updated']]], $notes('public'));
        self::assertSame([], $notes('internal'));
    }

    /**
     * Test that every newer change's document hook runs newest first, each
     * finding the operations it names by route name or Controller@action.
     *
     * @return void
     */
    public function testNewerChangesDowngradeTheDocumentNewestFirst(): void
    {
        $index    = $this->documented('/users', [PathFixtureController::class, 'index'], 'users.index');
        $document = [
            'paths'      => ['/users' => ['get' => ['tags' => ['User']]]],
            'components' => ['schemas' => ['FilterableUser' => ['properties' => ['id' => [], 'name' => []], 'required' => ['id', 'name']]]],
        ];

        $older = $this->versioner('2026-01-01')->downgrade($document, ['/users' => ['get' => $index]]);

        self::assertSame(['id,full_name'], $this->seen);
        self::assertSame(['/users' => ['get' => ['tags' => ['User'], 'deprecated' => true, 'summary' => 'Users']]], $older['paths']);
        self::assertSame(['id', 'full_name'], $older['components']['schemas']['FilterableUser']['required']);
        self::assertSame($document, $this->versioner('2027-01-01')->downgrade($document, ['/users' => ['get' => $index]]));
        self::assertSame(['id,full_name'], $this->seen);
    }

    /**
     * Test that a downgraded document gains the shared example of each error
     * its operations reference, as one a change restored, keeping those it
     * holds.
     *
     * @return void
     */
    public function testDowngradeAddsTheSharedExampleOfEachReferencedError(): void
    {
        $document = [
            'paths'      => ['/up' => ['get' => ['responses' => [500 => self::SERVER_ERROR]]]],
            'components' => ['schemas' => [], 'examples' => ['Error10103' => ['summary' => 'Kept.']]],
        ];

        $examples = $this->versioner('2027-01-01')->downgrade($document, [])['components']['examples'];

        self::assertSame(['Error10001', 'Error10103'], self::keys($examples));
        self::assertSame(10001, $examples['Error10001']['value']['error']['code']);
        self::assertSame(['summary' => 'Kept.'], $examples['Error10103']);
    }

    /**
     * Test that each operation in the versioned group requires the version
     * header, fixed to the version, and documents the version on its responses
     * beside the negotiation refusals, while the others are left alone.
     *
     * @return void
     */
    public function testNegotiatingOperationsDocumentTheVersionAndItsRefusals(): void
    {
        $up       = ['responses' => [200 => ['description' => 'Up.']]];
        $document = $this->versioner('2027-01-01')->negotiate([
            'paths' => [
                '/users' => ['post' => $up, 'get' => [
                    'parameters' => [['name' => 'page', 'in' => 'query']],
                    'responses'  => [
                        200 => ['description' => 'OK.', 'headers' => ['ETag' => ['$ref' => '#/components/headers/ETag']]],
                        204 => 'Malformed.',
                        500 => self::SERVER_ERROR,
                    ],
                ]],
                '/users/{user}' => ['get' => ['responses' => []]],
                '/up'           => ['get' => $up],
            ],
            'components' => [
                'schemas'  => ['Error10001' => ['description' => 'Kept.']],
                'examples' => ['Error10001' => ['summary' => 'Kept.']],
                'headers'  => ['ETag' => ['description' => 'The tag.']],
            ],
        ], $this->operations());

        $operation = $document['paths']['/users']['get'];
        $version   = ['Api-Version' => ['$ref' => '#/components/headers/Api-Version']];
        $refusals  = [['$ref' => '#/components/schemas/Error10202'], ['$ref' => '#/components/schemas/Error10203']];

        self::assertSame([
            ['name' => 'page', 'in' => 'query'],
            ['name' => 'Api-Version', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'const' => '2027-01-01'], 'example' => '2027-01-01'],
        ], $operation['parameters']);
        self::assertSame([200, 204, 400, 410, 500], self::keys($operation['responses']));
        self::assertSame('Malformed.', $operation['responses'][204]);
        self::assertSame(['ETag' => ['$ref' => '#/components/headers/ETag'], ...$version], $operation['responses'][200]['headers']);
        self::assertSame([...self::SERVER_ERROR, 'headers' => $version], $operation['responses'][500]);
        self::assertSame(['$ref' => '#/components/schemas/Error10204'], $operation['responses'][410]['content']['application/json']['schema']);
        self::assertSame(['oneOf' => $refusals], $operation['responses'][400]['content']['application/json']['schema']);
        self::assertNull($operation['responses'][400]['headers'] ?? null);
        self::assertSame($operation['parameters'][1], $document['paths']['/users/{user}']['get']['parameters'][0]);
        self::assertSame($up, $document['paths']['/users']['post']);
        self::assertSame(['get' => $up], $document['paths']['/up']);

        $components = $document['components'];

        self::assertSame(['Error10001', 'Error10202', 'Error10203', 'Error10204'], self::keys($components['schemas']));
        self::assertSame(['description' => 'Kept.'], $components['schemas']['Error10001']);
        self::assertSame(['Error10001', 'Error10202', 'Error10203', 'Error10204'], self::keys($components['examples']));
        self::assertSame(['summary' => 'Kept.'], $components['examples']['Error10001']);
        self::assertSame(['ETag' => ['description' => 'The tag.'], 'Api-Version' => [
            'description' => 'The API version the response is in.',
            'schema'      => ['type' => 'string', 'const' => '2027-01-01'],
            'example'     => '2027-01-01',
        ]], $components['headers']);
    }

    /**
     * Test that the version header is optional when a fallback is configured or
     * a pin resolver bound, and a request is refused for the want of one only
     * when no fallback stands in for a caller the resolver pins to none.
     *
     * @return void
     */
    public function testVersionHeaderIsOptionalWithAFallbackOrAPinResolver(): void
    {
        Config::set('api-toolkit.versioning.fallback', '2026-01-01');

        self::assertSame([false, ['Error10203']], $this->headerRequirement());

        Config::set('api-toolkit.versioning.fallback', null);

        $this->app?->instance(ResolvesPinnedApiVersion::class, new class implements ResolvesPinnedApiVersion {
            /**
             * Resolve no pinned version.
             *
             * @param  \Illuminate\Http\Request  $request
             * @return string|null
             */
            #[\Override]
            public function resolve(Request $request): ?string
            {
                return null;
            }
        });

        self::assertSame([false, ['Error10202', 'Error10203']], $this->headerRequirement());
    }

    /**
     * Test that a deprecated version's responses document its deprecation,
     * sunset and migration guide headers.
     *
     * @return void
     */
    public function testDeprecatedVersionDocumentsItsLifecycleHeaders(): void
    {
        $document = $this->versioner('2026-01-01')->negotiate(['paths' => ['/users' => ['get' => ['responses' => [200 => ['description' => 'OK.']]]]]], $this->operations());

        self::assertSame(['Api-Version', 'Deprecation', 'Sunset', 'Link'], self::keys($document['paths']['/users']['get']['responses'][200]['headers']));
        self::assertSame([
            'Api-Version' => ['description' => 'The API version the response is in.', 'schema' => ['type' => 'string', 'const' => '2026-01-01'], 'example' => '2026-01-01'],
            'Deprecation' => [
                'description' => 'The date the API version is deprecated from, as @ and its Unix time.',
                'schema'      => ['type' => 'string', 'const' => '@1798761600'],
                'example'     => '@1798761600',
            ],
            'Sunset' => [
                'description' => 'The date the API version stops being served.',
                'schema'      => ['type' => 'string', 'const' => 'Wed, 01 Dec 2027 00:00:00 GMT'],
                'example'     => 'Wed, 01 Dec 2027 00:00:00 GMT',
            ],
            'Link' => [
                'description' => 'Links the guide to migrating off the API version as <https://example.com/migrating>; rel="deprecation", beside any other link.',
                'schema'      => ['type' => 'string'],
            ],
        ], $document['components']['headers']);
    }

    /**
     * Test that a document whose operations negotiate no version, or which has
     * no operations or no paths at all, is left as it is.
     *
     * @return void
     */
    public function testDocumentWithoutNegotiatingOperationsIsLeftAlone(): void
    {
        $document = ['paths' => ['/up' => ['get' => ['responses' => [200 => ['description' => 'Up.']]]]], 'components' => ['schemas' => []]];
        $empty    = ['paths' => (object) [], 'components' => ['schemas' => []]];

        self::assertSame($document, $this->versioner('2027-01-01')->negotiate($document, $this->operations()));
        self::assertSame($empty, $this->versioner('2027-01-01')->negotiate($empty, []));
        self::assertSame(['openapi' => '3.1.0'], $this->versioner('2027-01-01')->negotiate(['openapi' => '3.1.0'], []));
    }

    /**
     * Test that the info names the version and its lifecycle, and every
     * published version is listed newest first with its lifecycle and the notes
     * of the changes it introduced, whatever the date.
     *
     * @return void
     */
    public function testDocumentDescribesEveryPublishedVersion(): void
    {
        $routes = [
            $this->documented('/users', [PathFixtureController::class, 'store'], 'users.store'),
            $this->documented('/reports/legacy', static fn (): string => 'legacy', 'reports.legacy'),
        ];
        $unversioned = ['info' => ['title' => 'Example API', 'version' => '1.0.0'], 'components' => ['schemas' => []]];
        $describe    = fn (): array => $this->versioner('2026-01-01')->describe($unversioned, new DocumentedRoutes(['public' => $routes], false), 'public');

        Carbon::setTestNow(Carbon::parse('2025-01-01', 'UTC'));

        $document = $describe();

        self::assertSame([
            'title'                       => 'Example API',
            'version'                     => '2026-01-01',
            'x-api-version-deprecated-at' => '2027-01-01',
            'x-api-version-sunset-at'     => '2027-12-01',
        ], $document['info']);
        self::assertSame([
            ['version' => '2028-01-01', 'deprecated_at' => null, 'sunset_at' => null, 'retired' => false, 'guide' => null, 'changes' => [
                ['kind' => 'breaking', 'title' => 'The user name field is renamed to full_name.', 'description' => null, 'endpoints' => [], 'migration' => null],
            ]],
            ['version' => '2027-01-01', 'deprecated_at' => null, 'sunset_at' => null, 'retired' => false, 'guide' => 'https://example.com/2027', 'changes' => [
                [
                    'kind'        => 'changed',
                    'title'       => 'The user full_name field is renamed to name wherever a user is rendered.',
                    'description' => null,
                    'endpoints'   => ['GET /users'],
                    'migration'   => null,
                ],
                ['kind' => 'breaking', 'title' => 'The user full_name field is renamed to name.', 'description' => null, 'endpoints' => ['GET /users'], 'migration' => null],
            ]],
            ['version' => '2026-06-01', 'deprecated_at' => null, 'sunset_at' => null, 'retired' => false, 'guide' => null, 'changes' => [
                [
                    'kind'        => 'breaking',
                    'title'       => 'The legacy report operations are removed.',
                    'description' => 'Reports are read through the `/reports` endpoint.',
                    'endpoints'   => ['GET /reports/legacy'],
                    'migration'   => ['before' => '`GET /reports/legacy`', 'after' => '`GET /reports`'],
                ],
                ['kind' => 'breaking', 'title' => 'A change scripted by the test.', 'description' => null, 'endpoints' => [], 'migration' => null],
            ]],
            [
                'version'       => '2026-01-01',
                'deprecated_at' => '2027-01-01',
                'sunset_at'     => '2027-12-01',
                'retired'       => false,
                'guide'         => 'https://example.com/migrating',
                'changes'       => [],
            ],
            ['version' => '2025-06-01', 'deprecated_at' => null, 'sunset_at' => null, 'retired' => true, 'guide' => null, 'changes' => []],
        ], $document['x-api-versions']);

        Carbon::setTestNow(Carbon::parse('2029-01-01', 'UTC'));

        self::assertSame($document, $describe());
        self::assertSame(['version' => '2027-01-01'], $this->versioner('2027-01-01')->describe([], new DocumentedRoutes([], false), 'public')['info']);
    }

    /**
     * Test that, with the published versions undocumented, the info names only
     * the version, keeping the lifecycle keys the document already holds, and
     * any versions a hook listed are removed.
     *
     * @return void
     */
    public function testDescribeLeavesTheCatalogueOutWhenApiVersionsIsOff(): void
    {
        Config::set('api-toolkit.openapi.api_versions', false);

        $document = [
            'info'           => ['title' => 'Example API', 'version' => '1.0.0', 'x-api-version-sunset-at' => '2030-01-01'],
            'components'     => ['schemas' => []],
            'x-api-versions' => [['version' => '2026-01-01']],
        ];

        self::assertSame(
            ['info' => ['title' => 'Example API', 'version' => '2026-01-01', 'x-api-version-sunset-at' => '2030-01-01'], 'components' => ['schemas' => []]],
            $this->versioner('2026-01-01')->describe($document, new DocumentedRoutes([], false), 'public'),
        );
    }

    /**
     * Test that a change's endpoints are the paths and verbs of the audience's
     * operations it names, in the order it names them, once each and whether or
     * not the version serves them, leaving out names the audience does not
     * document.
     *
     * @return void
     */
    public function testEndpointsAreTheAudienceRoutesTheChangeNames(): void
    {
        $this->app?->instance(ScriptedChange::class, new ScriptedChange(endpointNames: [
            TestingController::class . '@legacy',
            'users.update',
            'users.update',
            'posts.show',
            'admin.users',
            'users.missing',
        ]));

        $show   = (new Route(['GET'], '/posts/{post?}', static fn (): string => 'post'))->name('posts.show');
        $update = (new Route(['PUT', 'PATCH'], '/users/{user}', static fn (): string => 'updated'))->name('users.update');
        $notes  = $this->notes([
            'public' => [
                self::form($update, '/users/{user}', ['put', 'patch']),
                self::form($show, '/posts/{post}'),
                self::form($show, '/posts', full: false),
                $this->documented('/reports/archive', [TestingController::class, 'legacy']),
            ],
            'admin' => [$this->documented('/admin/users', static fn (): string => 'users', 'admin.users')],
        ])[2];

        self::assertSame(['GET /reports/archive'], $notes[0]['endpoints']);
        self::assertSame(['GET /reports/archive', 'PUT /users/{user}', 'PATCH /users/{user}', 'GET /posts/{post}', 'GET /posts'], $notes[1]['endpoints']);
    }

    /**
     * Test that a path and verb an optional parameter's shorter form shares
     * with another route is an endpoint of the route owning it alone.
     *
     * @return void
     */
    public function testShadowedFormIsNotAnEndpointOfItsRoute(): void
    {
        $show   = (new Route(['GET'], '/posts/{post?}', static fn (): string => 'post'))->name('posts.show');
        $routes = ['public' => [
            self::form($show, '/posts/{post}'),
            self::form($show, '/posts', full: false),
            $this->documented('/posts', static fn (): string => 'posts', 'posts.index'),
        ]];

        $endpoints = function (string $name) use ($routes): mixed {
            $this->app?->instance(ScriptedChange::class, new ScriptedChange(endpointNames: [$name]));

            return $this->notes($routes)[2][0]['endpoints'];
        };

        self::assertSame(['GET /posts/{post}'], $endpoints('posts.show'));
        self::assertSame(['GET /posts'], $endpoints('posts.index'));
    }

    /**
     * Test that a version lists only the changes concerning the audience: those
     * naming nothing, an operation or endpoint it documents, or a resource it
     * holds.
     *
     * @return void
     */
    public function testListedChangesAreThoseConcerningTheAudience(): void
    {
        $this->app?->instance(ScriptedChange::class, new ScriptedChange([VersionChange::EVERY_OPERATION]));

        $index    = $this->documented('/users', [PathFixtureController::class, 'index'], 'users.index');
        $archive  = $this->documented('/reports/archive', [TestingController::class, 'legacy']);
        $staged   = ['The user name field is renamed to full_name.'];
        $scripts  = ['A change scripted by the test.'];
        $rendered = 'The user full_name field is renamed to name wherever a user is rendered.';

        self::assertSame([$staged, [], $scripts, [], []], $this->listedChanges([], ['Post' => []]));
        self::assertSame([$staged, ['The user full_name field is renamed to name.'], $scripts, [], []], $this->listedChanges([$index], []));
        self::assertSame([$staged, [$rendered], $scripts, [], []], $this->listedChanges([], ['FilterableUser' => []]));
        self::assertSame([$staged, [], ['The legacy report operations are removed.', ...$scripts], [], []], $this->listedChanges([$archive], ['Post' => []]));

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(endpointNames: ['users.missing', 'users.index']));

        self::assertSame($scripts, $this->listedChanges([$index], [])[2]);
        self::assertSame([], $this->listedChanges([], [])[2]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(['users.index'], endpointNames: []));

        self::assertSame($scripts, $this->listedChanges([$index], [])[2]);
        self::assertSame([], $this->listedChanges([], [])[2]);
    }

    /**
     * List the titles of the changes each published version lists, newest
     * first, for the public audience documenting the routes and schemas.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>  $routes
     * @param  array<string, mixed>  $schemas
     * @return list<list<mixed>>
     */
    private function listedChanges(array $routes, array $schemas): array
    {
        return array_map(
            static fn (array $notes): array => array_column($notes, 'title'),
            $this->notes(['public' => $routes], $schemas),
        );
    }

    /**
     * List the notes of the changes each published version lists, newest first,
     * for the public audience among the audiences' routes.
     *
     * @param  array<string, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>  $routes
     * @param  array<string, mixed>  $schemas
     * @return list<list<array<string, mixed>>>
     */
    private function notes(array $routes, array $schemas = []): array
    {
        /** @var list<array{changes: list<array<string, mixed>>}> $versions */
        $versions = $this->versioner('2027-01-01')->describe(['components' => ['schemas' => $schemas]], new DocumentedRoutes($routes, false), 'public')['x-api-versions'];

        return array_column($versions, 'changes');
    }

    /**
     * Read whether the version header is required and the refusals answering
     * 400 when the document is fitted to the version.
     *
     * @return array{mixed, list<array-key>}
     */
    private function headerRequirement(): array
    {
        $operation = $this->versioner('2027-01-01')->negotiate(['paths' => ['/users' => ['get' => ['responses' => []]]]], $this->operations())['paths']['/users']['get'];

        return [$operation['parameters'][0]['required'], self::keys($operation['responses'][400]['content']['application/json']['examples'])];
    }

    /**
     * Read the keys of a value asserted to be an array.
     *
     * @param  mixed  $value
     * @return list<array-key>
     */
    private static function keys(mixed $value): array
    {
        self::assertIsArray($value);

        return array_keys($value);
    }

    /**
     * Map the users index and show in the api group, and a users import and the
     * health check outside it, by path and verb.
     *
     * @return array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>
     */
    private function operations(): array
    {
        return [
            '/users' => [
                'post' => $this->documented('/users', static fn (): string => 'imported', 'users.import', []),
                'get'  => $this->documented('/users', [PathFixtureController::class, 'index'], 'users.index'),
            ],
            '/users/{user}' => ['get' => $this->documented('/users/{user}', [PathFixtureController::class, 'show'], 'users.show')],
            '/up'           => ['get' => $this->documented('/up', static fn (): string => 'up', 'up', [])],
        ];
    }

    /**
     * Build a documented GET route.
     *
     * @param  string  $path
     * @param  array<array-key, string>|\Closure(): string  $action
     * @param  string|null  $name
     * @param  list<string>  $middleware
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private function documented(string $path, array|\Closure $action, ?string $name = null, array $middleware = ['api']): DocumentedRoute
    {
        $route = (new Route(['GET'], $path, $action))->middleware($middleware);

        if ($name !== null) {
            $route->name($name);
        }

        return self::form($route, $path);
    }

    /**
     * Build one documented path form of a route.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  string  $path
     * @param  non-empty-list<string>  $verbs
     * @param  bool  $full
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private static function form(Route $route, string $path, array $verbs = ['get'], bool $full = true): DocumentedRoute
    {
        return new DocumentedRoute($route, null, '', new RoutePathForm($path, [], [], $full), $verbs, null, 'Users', [], null, false, $path, null);
    }

    /**
     * Build a documented webhook sent since the given version.
     *
     * @param  string  $name
     * @param  string|null  $since
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook
     */
    private static function webhook(string $name, ?string $since = null): DocumentedWebhook
    {
        return new DocumentedWebhook(UserUpdatedWebhook::class, new Webhook($name, UserResource::class, since: $since), 'Webhooks', null);
    }

    /**
     * Build the versioner fitting a document to the given version.
     *
     * @param  string  $date
     * @return \SineMacula\ApiToolkit\Versioning\OpenApi\DocumentVersioner
     */
    private function versioner(string $date): DocumentVersioner
    {
        $versioner = $this->app?->make(DocumentVersioner::class, ['version' => VersioningSettings::registry()->get($date)]);

        assert($versioner instanceof DocumentVersioner);

        return $versioner;
    }
}
