<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\Operation;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Naming\OperationIdCollisionGuard;
use SineMacula\ApiToolkit\OpenApi\Naming\OperationIds;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;

/**
 * Collects the documentable routes of every exported audience in one walk of
 * the route table.
 *
 * Only attributes and the resource map are read, so the walk stays cheap enough
 * to run for every audience on each export.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DocumentedRouteCollector
{
    /** The HTTP verbs documented as OpenAPI operations */
    private const array DOCUMENTED_VERBS = ['GET', 'PUT', 'POST', 'DELETE', 'PATCH', 'TRACE'];

    /** The REST actions documented from the resource contract */
    private const array RESOURCE_ACTIONS = ['index', 'show', 'store', 'update', 'destroy'];

    /**
     * Constructor.
     *
     * @param  \Illuminate\Routing\Router  $router
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceResolver  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentableRouteFilter  $routeFilter
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver  $tags
     */
    public function __construct(

        /** The router whose route table describes the documentable surface. */
        private Router $router,

        /** The metadata catalogue mapping models to their resources. */
        private MetadataCatalogue $catalogue,

        /** The resolver deciding audience membership per route. */
        private AudienceResolver $audience,

        /** The registry supplying each audience's posture. */
        private AudienceConfiguration $audiences,

        /** The filter dropping framework and tooling routes from the surface. */
        private DocumentableRouteFilter $routeFilter,

        /** The resolver naming the tag each operation is grouped under. */
        private TagResolver $tags,
    ) {}

    /**
     * Collect the documentable routes of each of the given audiences, beside
     * the webhooks each documents.
     *
     * @param  list<string>  $audiences
     * @param  array<array-key, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>  $webhooks
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     */
    public function collect(array $audiences, array $webhooks = []): DocumentedRoutes
    {
        $idsEnabled = OpenApiSettings::shouldExportOperationIds();
        $postures   = [];
        $byAudience = [];

        foreach ($audiences as $audience) {
            $postures[$audience]   = $this->audiences->postureFor($audience);
            $byAudience[$audience] = [];
        }

        foreach ($this->router->getRoutes()->getRoutes() as $route) {

            $collected = $this->collectRoute($route, $postures, $idsEnabled);

            if ($collected === null) {
                continue;
            }

            foreach ($collected['audiences'] as $audience) {
                array_push($byAudience[$audience], ...$collected['routes']);
            }
        }

        $routes = new DocumentedRoutes($byAudience, $idsEnabled, $webhooks);

        if ($idsEnabled) {
            $this->assertUniqueIds($routes);
        }

        return $routes;
    }

    /**
     * Assert that no two exported operations or webhooks share an id across the
     * audiences.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes  $routes
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     */
    private function assertUniqueIds(DocumentedRoutes $routes): void
    {
        $operations = [];

        foreach ($routes->audiences() as $audience) {
            $operations[$audience] = $routes->operations($audience);
        }

        (new OperationIdCollisionGuard)->assertUnique($operations, $routes->webhooksByAudience);
    }

    /**
     * Resolve the route's path forms and the audiences it joins, or null when
     * it is not documentable or joins none.
     *
     * A fallback route answers unmatched paths, so it is never an operation.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  array<string, \SineMacula\ApiToolkit\Enums\AudiencePosture>  $postures
     * @param  bool  $idsEnabled
     * @return array{routes: non-empty-list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>, audiences: non-empty-list<string>}|null
     */
    private function collectRoute(Route $route, array $postures, bool $idsEnabled): ?array
    {
        $controllerClass = $this->resolveControllerClass($route);
        $action          = $route->getActionMethod();
        $verbs           = $this->verbs($route);

        if ($route->isFallback || $verbs === [] || $this->routeFilter->isExcluded($controllerClass, $route)) {
            return null;
        }

        $members = [];

        foreach (array_map('strval', array_keys($postures)) as $audience) {

            if (!$this->audience->isInAudience($audience, $postures[$audience], $controllerClass, $action, $route)) {
                continue;
            }

            $members[] = $audience;
        }

        return $members === [] ? null : ['routes' => $this->documentRoute($route, $controllerClass, $action, $verbs, $idsEnabled), 'audiences' => $members];
    }

    /**
     * Resolve the resource, tag and summary of a documentable route once, and
     * document each of its path forms, shortest first.
     *
     * Every form falls back to the shortest form's first-verb operationId, or
     * to its own when the ids are taken from the method and path.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  non-empty-list<string>  $verbs
     * @param  bool  $idsEnabled
     * @return non-empty-list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>
     */
    private function documentRoute(Route $route, ?string $controllerClass, string $action, array $verbs, bool $idsEnabled): array
    {
        $resource  = $this->resourceFor($controllerClass, $action);
        $declared  = $this->declaredFor($controllerClass, $action, $resource);
        $operation = $this->attributeOf($controllerClass, $action, Operation::class);
        $tag       = $this->tags->resolve($controllerClass, $action, $route, $resource['schema'] ?? null);
        $forms     = (new RoutePathFormResolver)->resolve($route);
        $shared    = OperationIds::base($route, $controllerClass, $action, $operation?->id) !== null;
        $ids       = array_map(
            static fn (RoutePathForm $form): array => $idsEnabled ? OperationIds::derive($route, $controllerClass, $action, $verbs, $form, $operation?->id) : [],
            $forms,
        );

        return array_map(static fn (RoutePathForm $form, array $formIds, int $index): DocumentedRoute => new DocumentedRoute(
            $route,
            $controllerClass,
            $action,
            $form,
            $verbs,
            $resource,
            $tag,
            $formIds,
            $operation?->summary,
            $operation?->id !== null,
            $forms[$shared ? 0 : $index]->path,
            $ids[$shared ? 0 : $index][$verbs[0]] ?? null,
            $declared,
        ), $forms, $ids, array_keys($forms));
    }

    /**
     * Read the given attribute declared on the action, if any.
     *
     * @template TAttribute of object
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  class-string<TAttribute>  $attribute
     * @return TAttribute|null
     */
    private function attributeOf(?string $controllerClass, string $action, string $attribute): ?object
    {
        if ($controllerClass === null || !method_exists($controllerClass, $action)) {
            return null;
        }

        $attributes = (new \ReflectionMethod($controllerClass, $action))->getAttributes($attribute);

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    /**
     * Resolve the registered resource the action declares it answers with
     * through the query, read over the action's own model when the resource
     * presents it, else over the one model registered for it.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  array{model: class-string<\Illuminate\Database\Eloquent\Model>, resource: class-string, schema: string}|null  $resource
     * @return array{model: class-string<\Illuminate\Database\Eloquent\Model>, resource: class-string, schema: string, collection: bool}|null
     */
    private function declaredFor(?string $controllerClass, string $action, ?array $resource): ?array
    {
        $directive = $this->attributeOf($controllerClass, $action, ResponseSchema::class);

        if ($directive === null || !$directive->queryable) {
            return null;
        }

        $classes = array_unique($directive->schemas);
        $class   = count($classes) === 1 ? reset($classes) : null;

        if ($class === null || !is_subclass_of($class, JsonResource::class)) {
            return null;
        }

        /** @var list<class-string<\Illuminate\Database\Eloquent\Model>> $models */
        $models = $this->catalogue->getResourceModels()[$class] ?? [];

        if ($resource !== null && in_array($resource['model'], $models, true)) {
            $models = [$resource['model']];
        }

        return count($models) === 1
            ? ['model' => $models[0], 'resource' => $class, 'schema' => SchemaComponentName::fromResource($class), 'collection' => $directive->collection]
            : null;
    }

    /**
     * Resolve the model and component schema name of the resource the action
     * serves.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array{model: class-string<\Illuminate\Database\Eloquent\Model>, resource: class-string, schema: string}|null
     */
    private function resourceFor(?string $controllerClass, string $action): ?array
    {
        if ($controllerClass === null || !is_subclass_of($controllerClass, AuthorizedController::class) || !in_array($action, self::RESOURCE_ACTIONS, true)) {
            return null;
        }

        $modelClass    = $this->resolveModelClass($controllerClass);
        $resourceClass = $modelClass === null ? null : ($this->catalogue->getResourceMap()[$modelClass] ?? null);

        return $modelClass === null || $resourceClass === null
            ? null
            : ['model' => $modelClass, 'resource' => $resourceClass, 'schema' => SchemaComponentName::fromResource($resourceClass)];
    }

    /**
     * Resolve the normalised controller class handling the route, if any.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return class-string|null
     */
    private function resolveControllerClass(Route $route): ?string
    {
        $controllerClass = $route->getControllerClass();

        if ($controllerClass === null || $controllerClass === '') {
            return null;
        }

        $controllerClass = ltrim($controllerClass, '\\');

        return class_exists($controllerClass) ? $controllerClass : null;
    }

    /**
     * Resolve the model class the controller authorizes.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Http\Routing\AuthorizedController>  $controllerClass
     * @return class-string<\Illuminate\Database\Eloquent\Model>|null
     */
    private function resolveModelClass(string $controllerClass): ?string
    {
        try {
            return $controllerClass::getResourceModel();
        } catch (\LogicException) {
            return null;
        }
    }

    /**
     * List the documentable, lowercased HTTP verbs of the route.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return list<string>
     */
    private function verbs(Route $route): array
    {
        $verbs = [];

        foreach ($route->methods() as $verb) {

            if (!in_array($verb, self::DOCUMENTED_VERBS, true)) {
                continue;
            }

            $verbs[] = strtolower($verb);
        }

        return $verbs;
    }
}
