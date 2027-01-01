<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Enums\AudiencePosture;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentableRouteFilter;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver;
use Tests\Concerns\BuildsDocumentedRoutes;
use Tests\Fixtures\Models\ManualUser;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\OrganizationUserController;
use Tests\Fixtures\OpenApi\PathAttributelessController;
use Tests\Fixtures\OpenApi\PathDeclaredResourceUserController;
use Tests\Fixtures\OpenApi\PathExcludedController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathInvalidOperationController;
use Tests\Fixtures\OpenApi\PathOperationController;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\PathReflectionGapController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PathTaggedController;
use Tests\Fixtures\OpenApi\PathUnmappedController;
use Tests\Fixtures\OpenApi\Vendor\PathVendorController;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\OpenApi\WidgetShape;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the documented route collector.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DocumentedRouteCollector::class)]
final class DocumentedRouteCollectorTest extends TestCase
{
    use BuildsDocumentedRoutes;

    /**
     * Test that a resource action carries its resource, tag and handler.
     *
     * @return void
     */
    public function testResourceActionCarriesItsResourceTagAndHandler(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index']);

        $route = $this->route('/users');

        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User'], $route->resource);
        self::assertSame('User', $route->tag);
        self::assertSame(PathFixtureController::class, $route->controllerClass);
        self::assertSame('index', $route->action);
        self::assertSame(['get'], $route->verbs);
        self::assertSame([], $route->operationIds);
        self::assertNull($route->summary);
    }

    /**
     * Test that an action outside the resource contract carries no resource.
     *
     * @return void
     */
    public function testNonResourceActionsCarryNoResource(): void
    {
        $this->router()->get('users/export', [PathFixtureController::class, 'export']);
        $this->router()->get('plain', [PathPlainController::class, 'index']);
        $this->router()->get('posts', [PathUnmappedController::class, 'index']);
        $this->router()->get('drafts', [PathAttributelessController::class, 'index']);

        foreach (['/users/export', '/plain', '/posts', '/drafts'] as $path) {
            self::assertNull($this->route($path)->resource, $path);
        }

        self::assertSame('PathPlain', $this->route('/plain')->tag);
    }

    /**
     * Test that an action declaring a collection of one registered resource
     * declares it over the model the map pairs with it.
     *
     * @return void
     */
    public function testDeclaredCollectionOfARegisteredResourceIsDeclared(): void
    {
        $this->router()->get('lists', [PathResponseSchemaController::class, 'list']);
        $this->router()->get('repeated', [PathResponseSchemaController::class, 'duplicatedList']);

        $declared = ['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => true];

        self::assertSame($declared, $this->route('/lists')->declared);
        self::assertSame($declared, $this->route('/repeated')->declared);
    }

    /**
     * Test that an action declaring one registered resource as a single item
     * declares it over the model the map pairs with it.
     *
     * @return void
     */
    public function testDeclaredSingleRegisteredResourceIsDeclaredAsAnItem(): void
    {
        $this->router()->get('single', [PathResponseSchemaController::class, 'single']);
        $this->router()->get('duplicated', [PathResponseSchemaController::class, 'duplicated']);

        $declared = ['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => false];

        self::assertSame($declared, $this->route('/single')->declared);
        self::assertSame($declared, $this->route('/duplicated')->declared);
    }

    /**
     * Test that a nested index authorizing its parent declares the resource it
     * lists, not the parent's.
     *
     * @return void
     */
    public function testNestedIndexDeclaresTheResourceItLists(): void
    {
        $this->router()->get('organizations/{organization}/users', [OrganizationUserController::class, 'index']);

        $route = $this->route('/organizations/{organization}/users', 'get', [User::class => UserResource::class, Organization::class => OrganizationResource::class]);

        self::assertSame(['model' => Organization::class, 'resource' => OrganizationResource::class, 'schema' => 'Organization'], $route->resource);
        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => true], $route->declared);
    }

    /**
     * Test that a nested show authorizing its parent declares the resource it
     * answers with, not the parent's.
     *
     * @return void
     */
    public function testNestedShowDeclaresTheResourceItAnswersWith(): void
    {
        $this->router()->get('organizations/{organization}/users/{user}', [OrganizationUserController::class, 'show']);

        $route = $this->route('/organizations/{organization}/users/{user}', 'get', [User::class => UserResource::class, Organization::class => OrganizationResource::class]);

        self::assertSame(['model' => Organization::class, 'resource' => OrganizationResource::class, 'schema' => 'Organization'], $route->resource);
        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => false], $route->declared);
    }

    /**
     * Test that nothing is declared without a body naming one registered
     * resource alone, read through the query.
     *
     * @return void
     */
    public function testOnlyOneRegisteredResourceReadThroughTheQueryIsDeclared(): void
    {
        $actions = ['bare', 'unionList', 'resourcesList', 'widgets', 'unregisteredList', 'queryless', 'unregistered', 'plain', 'widget', 'mixed', 'resources', 'union'];

        foreach ($actions as $action) {
            $this->router()->get($action, [PathResponseSchemaController::class, $action]);
        }

        $this->router()->get('health', static fn (): null => null);

        $resourceMap = [User::class => UserResource::class, Organization::class => OrganizationResource::class, Tag::class => WidgetShape::class];
        $routes      = $this->collect(['public'], $resourceMap)->operations('public');

        foreach ([...$actions, 'health'] as $path) {
            self::assertNull($routes['/' . $path]['get']->declared, $path);
        }
    }

    /**
     * Test that a resource the map pairs with several models is declared only
     * over the one the route serves.
     *
     * @return void
     */
    public function testResourceOfSeveralModelsIsDeclaredOnlyOverTheRoutesOwn(): void
    {
        $this->router()->get('lists', [PathResponseSchemaController::class, 'list']);
        $this->router()->get('single', [PathResponseSchemaController::class, 'single']);
        $this->router()->get('users', [PathDeclaredResourceUserController::class, 'index']);
        $this->router()->get('users/{user}', [PathDeclaredResourceUserController::class, 'show']);

        $routes = $this->collect(['public'], [User::class => UserResource::class, ManualUser::class => UserResource::class])->operations('public');

        self::assertNull($routes['/lists']['get']->declared);
        self::assertNull($routes['/single']['get']->declared);
        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => true], $routes['/users']['get']->declared);
        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => false], $routes['/users/{user}']['get']->declared);
    }

    /**
     * Test that an additional resource of several models is read over the model
     * of the controller that names it, not that model's canonical resource.
     *
     * @return void
     */
    public function testAdditionalResourceIsDeclaredOverTheControllersModel(): void
    {
        $this->router()->get('users', [PathDeclaredResourceUserController::class, 'index']);

        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([User::class => PostResource::class]);
        $catalogue->method('getResourceModels')->willReturn([PostResource::class => [User::class], UserResource::class => [ManualUser::class, User::class]]);

        $route = $this->collectWith($catalogue, ['public'])->operations('public')['/users']['get'];

        self::assertSame(['model' => User::class, 'resource' => UserResource::class, 'schema' => 'User', 'collection' => true], $route->declared);
    }

    /**
     * Test that a routed action absent from its controller is still collected.
     *
     * @return void
     */
    public function testRoutedActionAbsentFromControllerIsCollected(): void
    {
        $this->router()->delete('gaps/{gap}', [PathReflectionGapController::class, 'destroy']);

        $route = $this->route('/gaps/{gap}', 'delete');

        self::assertSame('destroy', $route->action);
        self::assertSame(['delete'], $route->verbs);
        self::assertSame('User', $route->tag);
    }

    /**
     * Test that a closure or a missing controller carries no controller class.
     *
     * @return void
     */
    public function testClosureAndMissingControllerCarryNoControllerClass(): void
    {
        $this->router()->get('health', static fn (): null => null);
        $this->router()->get('ghosts', 'App\Http\Controllers\GhostController@index');

        self::assertNull($this->route('/health')->controllerClass);
        self::assertSame('health', $this->route('/health')->tag);
        self::assertNull($this->route('/ghosts')->controllerClass);
    }

    /**
     * Test that a route with an optional parameter is collected once per path
     * form, shortest first, each form sharing the route's metadata and the
     * shortest form's path and primary id.
     *
     * @return void
     */
    public function testOptionalParameterIsCollectedOncePerPathForm(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->match(['GET', 'POST'], 'users/{user?}', [PathFixtureController::class, 'show'])->name('users.show');

        [$bare, $full] = $this->collect(['public'])->in('public');

        self::assertSame(['/users', '/users/{user}'], [$bare->form->path, $full->form->path]);
        self::assertSame(['get' => 'users.show', 'post' => 'users.show.post'], $bare->operationIds);
        self::assertSame(['get' => 'users.show.user', 'post' => 'users.show.user.post'], $full->operationIds);

        foreach ([$bare, $full] as $form) {
            self::assertSame('/users', $form->primaryPath);
            self::assertSame('users.show', $form->primaryOperationId);
            self::assertSame('User', $form->tag);
            self::assertSame(['get', 'post'], $form->verbs);
        }
    }

    /**
     * Test that each path form of an unnamed closure falls back to its own
     * method-and-path id, which names that form alone.
     *
     * @return void
     */
    public function testFormsOfAnUnnamedClosureFallBackToTheirOwnPathIds(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->match(['GET', 'POST'], 'reports/{period?}', static fn (): null => null);

        [$bare, $full] = $this->collect(['public'])->in('public');

        self::assertSame(['get' => 'get.reports', 'post' => 'post.reports'], $bare->operationIds);
        self::assertSame(['get' => 'get.reports.period', 'post' => 'post.reports.period'], $full->operationIds);
        self::assertSame(['/reports', 'get.reports'], [$bare->primaryPath, $bare->primaryOperationId]);
        self::assertSame(['/reports/{period}', 'get.reports.period'], [$full->primaryPath, $full->primaryOperationId]);
    }

    /**
     * Test that an unnamed closure on the path a shorter form also matches
     * keeps its method-and-path id without a collision.
     *
     * @return void
     */
    public function testUnnamedClosureOnAShorterFormsPathKeepsItsPathId(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->get('reports', static fn (): null => null);
        $this->router()->get('reports/{period?}', static fn (): null => null);

        $operations = $this->collect(['public'])->operations('public');

        self::assertSame(['get' => 'get.reports'], $operations['/reports']['get']->operationIds);
        self::assertSame('reports', $operations['/reports']['get']->route->uri());
        self::assertSame(['get' => 'get.reports.period'], $operations['/reports/{period}']['get']->operationIds);
    }

    /**
     * Test that the primary id is null for every form while ids are off.
     *
     * @return void
     */
    public function testPrimaryIdIsNullWhileIdsAreOff(): void
    {
        $this->router()->get('reports/{period?}', static fn (): null => null)->name('reports.show');

        foreach ($this->collect(['public'])->in('public') as $form) {
            self::assertSame([], $form->operationIds);
            self::assertNull($form->primaryOperationId);
        }
    }

    /**
     * Test that another route named after a longer form's id fails the
     * collection.
     *
     * @return void
     */
    public function testRouteNamedAfterALongerFormsIdThrows(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->get('reports/{period?}', static fn (): null => null)->name('reports.show');
        $this->router()->get('periods', static fn (): null => null)->name('reports.show.period');

        $this->expectException(OperationIdCollisionException::class);
        $this->expectExceptionMessage('The operationId "reports.show.period" is claimed by both [GET /reports/{period} (Closure)] and [GET /periods (Closure)].');

        $this->collect(['public']);
    }

    /**
     * Test that one route's form and verb suffixes producing one id fail the
     * collection.
     *
     * @return void
     */
    public function testFormAndVerbSuffixesProducingOneIdThrow(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->match(['GET', 'POST'], 'x/{period?}/{post?}', static fn (): null => null)->name('base');

        $this->expectException(OperationIdCollisionException::class);
        $this->expectExceptionMessage('The operationId "base.period.post" is claimed by both [POST /x/{period} (Closure)] and [GET /x/{period}/{post} (Closure)].');

        $this->collect(['public']);
    }

    /**
     * Test that the root route keeps a single slash.
     *
     * @return void
     */
    public function testRootRouteKeepsASingleSlash(): void
    {
        $this->router()->get('/', [PathPlainController::class, 'index']);

        self::assertSame('/', $this->route('/')->form->path);
    }

    /**
     * Test that a numeric audience name is collected like any other.
     *
     * @return void
     */
    public function testNumericAudienceNameIsCollected(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['2024' => []]);

        $this->router()->get('plain', [PathPlainController::class, 'index']);

        $routes = $this->collect(['2024']);

        self::assertSame(['2024'], $routes->audiences());
        self::assertSame(['/plain'], $this->paths($routes->in('2024')));
    }

    /**
     * Test that a method-level #[Tag] beats the class-level one.
     *
     * @return void
     */
    public function testExplicitTagOverridesDerivedTag(): void
    {
        $this->router()->get('widgets', [PathTaggedController::class, 'index']);
        $this->router()->get('reports', [PathTaggedController::class, 'report']);

        self::assertSame('Widgets', $this->route('/widgets')->tag);
        self::assertSame('Reports', $this->route('/reports')->tag);
    }

    /**
     * Test that filtered routes, a leading separator included, are dropped.
     *
     * @return void
     */
    public function testFilteredRoutesAreDropped(): void
    {
        $this->config()->set('api-toolkit.openapi.exclude.namespaces', ['Tests\Fixtures\OpenApi\Vendor']);

        $this->router()->get('vendor', [PathVendorController::class, 'index']);
        $this->router()->get('separated', ['\\' . PathVendorController::class, 'index']);
        $this->router()->get('secret', static fn (): null => null)->undocumented(); // @phpstan-ignore method.notFound
        $this->router()->get('plain', [PathPlainController::class, 'index']);

        self::assertSame(['/plain'], $this->paths($this->collect(['public'])->in('public')));
    }

    /**
     * Test that a route joins only the audiences it belongs to, as one shared
     * instance.
     *
     * @return void
     */
    public function testRouteJoinsOnlyItsAudiencesAsOneInstance(): void
    {
        $this->router()->get('excluded', [PathExcludedController::class, 'index']);
        $this->router()->get('plain', [PathPlainController::class, 'index']);

        $routes = $this->collect(['public', 'internal']);

        self::assertSame(['/plain'], $this->paths($routes->in('public')));
        self::assertSame(['/excluded', '/plain'], $this->paths($routes->in('internal')));
        self::assertSame($routes->in('public')[0], $routes->in('internal')[1]);
        self::assertSame(['public', 'internal'], $routes->audiences());
    }

    /**
     * Test that an allowlist audience excludes routes that opt into nothing.
     *
     * @return void
     */
    public function testAllowlistPostureExcludesUndeclaredRoutes(): void
    {
        $this->config()->set('api-toolkit.openapi.audiences', ['partner' => ['posture' => AudiencePosture::ALLOWLIST->value]]);

        $this->router()->get('plain', [PathPlainController::class, 'index']);

        self::assertSame(['partner' => []], $this->collect(['partner'])->byAudience);
    }

    /**
     * Test that a fallback route is left out of every audience.
     *
     * @return void
     */
    public function testFallbackRouteJoinsNoAudience(): void
    {
        $this->router()->get('plain', [PathPlainController::class, 'index']);
        $this->router()->fallback([PathPlainController::class, 'report']);

        $routes = $this->collect(['public', 'internal']);

        self::assertSame(['/plain'], $this->paths($routes->in('public')));
        self::assertSame(['/plain'], $this->paths($routes->in('internal')));
    }

    /**
     * Test that a route without a documentable verb is dropped before it is
     * resolved, and excluded verbs are dropped from the rest.
     *
     * @return void
     */
    public function testRouteWithoutADocumentableVerbIsDropped(): void
    {
        $this->router()->match(['HEAD'], 'ping', [PathPlainController::class, 'report']);
        $this->router()->options('preflight', [PathPlainController::class, 'index']);
        $this->router()->query('search', [PathPlainController::class, 'report']);
        $this->router()->match(['HEAD', 'GET'], 'pong', [PathPlainController::class, 'report']);

        $routes = $this->collect(['public'])->in('public');

        self::assertSame(['/pong'], $this->paths($routes));
        self::assertSame(['get'], $routes[0]->verbs);
    }

    /**
     * Test that a catch-all route documents only the verbs OpenAPI defines an
     * operation for.
     *
     * @return void
     */
    public function testCatchAllRouteDocumentsOnlyOpenApiOperationVerbs(): void
    {
        $this->router()->any('anything', [PathPlainController::class, 'report']);
        $this->router()->match(['TRACE'], 'trace', [PathPlainController::class, 'index']);

        $routes = $this->collect(['public'])->in('public');

        self::assertSame(['get', 'post', 'put', 'patch', 'delete'], $routes[0]->verbs);
        self::assertSame(['trace'], $routes[1]->verbs);
    }

    /**
     * Test that a route excluded from every audience never reads its
     * #[Operation], while one it joins does.
     *
     * @return void
     */
    public function testRouteExcludedEverywhereNeverReadsItsOperation(): void
    {
        $this->router()->get('invalid', [PathInvalidOperationController::class, 'index']);

        self::assertSame([], $this->collect(['public'])->in('public'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^An operation directive must declare an id or a summary$/');

        $this->collect(['internal']);
    }

    /**
     * Test that routes are collected in router collection order.
     *
     * @return void
     */
    public function testRoutesAreCollectedInRouterOrder(): void
    {
        $this->router()->get('c', [PathPlainController::class, 'index']);
        $this->router()->get('a', [PathPlainController::class, 'report']);
        $this->router()->get('b', [PathPlainController::class, 'index']);

        self::assertSame(['/c', '/a', '/b'], $this->paths($this->collect(['public'])->in('public')));
    }

    /**
     * Test that ids are empty while off and derived while on.
     *
     * @return void
     */
    public function testIdsAreEmptyWhileOffAndDerivedWhileOn(): void
    {
        $this->router()->match(['PUT', 'PATCH'], 'users/{user}', [PathFixtureController::class, 'update'])->name('users.update');

        $off = $this->collect(['public']);

        self::assertFalse($off->operationIdsEnabled);
        self::assertSame([], $this->route('/users/{user}', 'put')->operationIds);

        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $on = $this->collect(['public']);

        self::assertTrue($on->operationIdsEnabled);
        self::assertSame(['put' => 'users.update', 'patch' => 'users.update.patch'], $this->route('/users/{user}', 'put')->operationIds);
    }

    /**
     * Test that an environment spelling of true turns ids on.
     *
     * @return void
     */
    public function testIdsAreOnForAnEnvironmentSpellingOfTrue(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $this->config()->set('api-toolkit.openapi.operation_ids', '1');

        self::assertTrue($this->collect(['public'])->operationIdsEnabled);
        self::assertSame(['get' => 'users.index'], $this->route('/users')->operationIds);
    }

    /**
     * Test that the declared id and summary, and whether an id is declared, are
     * read from the method.
     *
     * @return void
     */
    public function testDeclaredIdAndSummaryAreReadFromTheMethod(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->get('widgets/{widget}', [PathOperationController::class, 'show'])->name('widgets.show');
        $this->router()->match(['PUT', 'PATCH'], 'widgets/{widget}', [PathOperationController::class, 'update']);

        $show   = $this->route('/widgets/{widget}', 'get');
        $update = $this->route('/widgets/{widget}', 'put');

        self::assertSame(['get' => 'widgets.showcase'], $show->operationIds);
        self::assertSame('Show a widget', $show->summary);
        self::assertTrue($show->operationIdDeclared);
        self::assertSame(['put' => 'path-operation.update', 'patch' => 'path-operation.update.patch'], $update->operationIds);
        self::assertSame('Update a widget', $update->summary);
        self::assertFalse($update->operationIdDeclared);
    }

    /**
     * Test that an unnamed controller served on two domains does not collide
     * with itself.
     *
     * @return void
     */
    public function testUnnamedControllerOnTwoDomainsDoesNotCollide(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        foreach (['a.example.com', 'b.example.com'] as $domain) {
            $this->router()->group(['domain' => $domain], static function (Router $router): void {
                $router->get('users', [PathPlainController::class, 'index']);
            });
        }

        $routes = $this->collect(['public', 'internal']);

        self::assertCount(2, $routes->in('public'));
        self::assertCount(1, $routes->operations('public')['/users']);
    }

    /**
     * Test that an unnamed controller served on two domains, each in its own
     * audience, does not collide with itself.
     *
     * @return void
     */
    public function testUnnamedControllerOnTwoDomainsInSeparateAudiencesDoesNotCollide(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        foreach (['a.example.com' => ['public', 'internal'], 'b.example.com' => ['internal', 'public']] as $domain => [$in, $out]) {
            $this->router()->group(['domain' => $domain], static function (Router $router) use ($in, $out): void {
                $router->get('users', [PathPlainController::class, 'index'])->documentedIn($in)->notDocumentedIn($out); // @phpstan-ignore method.notFound
            });
        }

        $routes = $this->collect(['public', 'internal']);

        self::assertSame('a.example.com', $routes->operations('public')['/users']['get']->route->getDomain());
        self::assertSame('b.example.com', $routes->operations('internal')['/users']['get']->route->getDomain());
    }

    /**
     * Test that routes in different audiences claiming one id fail the
     * collection.
     *
     * @return void
     */
    public function testCrossAudienceCollisionThrows(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);

        $this->router()->get('a', static fn (): null => null)->name('duplicate')->notDocumentedIn('internal'); // @phpstan-ignore method.notFound
        $this->router()->get('b', static fn (): null => null)->name('duplicate')->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $this->expectException(OperationIdCollisionException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            'The operationId "duplicate" is claimed by both [GET /a (Closure)] and [GET /b (Closure)].'
                . ' Ids must be unique across every audience: name the routes apart, or declare distinct #[Operation] ids on separate controller actions.',
            '/',
        ) . '$/');

        $this->collect(['public', 'internal']);
    }

    /**
     * Test that the given webhooks are carried beside the routes and share
     * their operationIds' uniqueness.
     *
     * @return void
     */
    public function testWebhooksAreCarriedAndShareTheIdUniqueness(): void
    {
        $this->config()->set('api-toolkit.openapi.operation_ids', true);
        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $webhook = self::documentedWebhook('user.updated', operationId: 'user.updated');

        self::assertSame([$webhook], $this->collect(['public'], webhooks: ['public' => [$webhook]])->webhooks('public'));

        $this->expectException(OperationIdCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The operationId "users.index" is claimed by both [GET /users (%s::index)] and [webhook users.updated (%s)].',
            PathFixtureController::class,
            UserUpdatedWebhook::class,
        ));

        $this->collect(['public'], webhooks: ['public' => [self::documentedWebhook('users.updated', operationId: 'users.index')]]);
    }

    /**
     * Test that a webhook's id is not checked while ids are off.
     *
     * @return void
     */
    public function testWebhooksAreNotCheckedWhileIdsAreOff(): void
    {
        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');

        $webhooks = ['public' => [self::documentedWebhook('a', operationId: 'users.index'), self::documentedWebhook('b', operationId: 'users.index')]];

        self::assertSame($webhooks['public'], $this->collect(['public'], webhooks: $webhooks)->webhooks('public'));
    }

    /**
     * Collect the routes of the given audiences under the resource map.
     *
     * @param  list<string>  $audiences
     * @param  array<class-string, class-string>  $resourceMap
     * @param  array<string, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>  $webhooks
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes
     */
    private function collect(array $audiences, array $resourceMap = [User::class => UserResource::class], array $webhooks = []): DocumentedRoutes
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn($resourceMap);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of($resourceMap));

        return $this->collectWith($catalogue, $audiences, $webhooks);
    }

    /**
     * Collect the routes of the given audiences from the catalogue.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  list<string>  $audiences
     * @param  array<string, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>  $webhooks
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes
     */
    private function collectWith(MetadataCatalogue $catalogue, array $audiences, array $webhooks = []): DocumentedRoutes
    {
        return (new DocumentedRouteCollector(
            $this->router(),
            $catalogue,
            new AudienceResolver,
            new AudienceConfiguration,
            new DocumentableRouteFilter,
            new TagResolver,
        ))->collect($audiences, $webhooks);
    }

    /**
     * Collect the public audience under the resource map and return the route
     * owning the path and verb.
     *
     * @param  string  $path
     * @param  string  $verb
     * @param  array<class-string, class-string>  $resourceMap
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private function route(string $path, string $verb = 'get', array $resourceMap = [User::class => UserResource::class]): DocumentedRoute
    {
        $route = $this->collect(['public'], $resourceMap)->operations('public')[$path][$verb] ?? null;

        self::assertInstanceOf(DocumentedRoute::class, $route, $path);

        return $route;
    }

    /**
     * List the routes' path templates in order.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>  $routes
     * @return list<string>
     */
    private function paths(array $routes): array
    {
        return array_map(static fn (DocumentedRoute $route): string => $route->form->path, $routes);
    }

    /**
     * Get the config repository instance.
     *
     * @return \Illuminate\Contracts\Config\Repository
     */
    private function config(): ConfigRepository
    {
        assert($this->app !== null);

        /** @var \Illuminate\Contracts\Config\Repository */
        return $this->app->make('config');
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
