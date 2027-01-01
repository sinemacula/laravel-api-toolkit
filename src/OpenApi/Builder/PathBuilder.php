<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use Illuminate\Validation\ValidationException;
use SineMacula\ApiToolkit\Contracts\HasVersionColumn;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;
use SineMacula\ApiToolkit\Exceptions\PreconditionRequiredException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedMediaTypeException;
use SineMacula\ApiToolkit\Http\Concurrency\IfMatch;
use SineMacula\ApiToolkit\Http\Middleware\RequireIfMatch;
use SineMacula\ApiToolkit\Http\Middleware\RequireJsonBody;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;
use SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeResolver;
use SineMacula\Http\Enums\HttpHeader;

/**
 * Builds the OpenAPI paths object from an audience's documented routes.
 *
 * A resource action keeps the full resource contract, less its query parameters
 * where it answers with no content, a GET declaring a registered resource
 * collection is documented as that resource's index, and any action declaring a
 * single registered resource takes its shaping parameters; any other route
 * still documents an operation with an undocumented body. A verb that replaces,
 * modifies or deletes documents its If-Match precondition, one that sends a
 * body its JSON body refusals, and either its Idempotency-Key.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class PathBuilder
{
    /** The path prefix under which schema components are referenced */
    private const string SCHEMA_REF_PREFIX = '#/components/schemas/';

    /** The media type every documented response body is served under */
    private const string MEDIA_TYPE = SuccessResponseBuilder::MEDIA_TYPE;

    /** The lowercased HTTP verbs that carry a documented request body */
    private const array BODY_VERBS = ['post', 'put', 'patch'];

    /** The example If-Match field, a weak entity tag of the shape the toolkit sends */
    private const string IF_MATCH_EXAMPLE = 'W/"3f786850e387550fdab836ed7e6dc881de23001b"';

    /** @var \SineMacula\ApiToolkit\OpenApi\Builder\DomainServerBuilder */
    private DomainServerBuilder $domainServers;

    /** @var \SineMacula\ApiToolkit\OpenApi\Builder\IdempotencyBuilder */
    private IdempotencyBuilder $idempotency;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder  $envelope
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver  $requestBody
     * @param  \SineMacula\ApiToolkit\OpenApi\Security\SecuritySchemeResolver  $security
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\QueryParameterBuilder  $queryParameters
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\PathParameterBuilder  $pathParameters
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder  $errors
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\SuccessResponseBuilder  $successResponse
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver  $middleware
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\DeclaredExampleBuilder  $examples
     */
    public function __construct(

        /** The builder assembling the shared response envelopes. */
        private EnvelopeBuilder $envelope,

        /** The resolver of a write action's request body. */
        private RequestBodyResolver $requestBody,

        /** The resolver deriving a route's security requirement. */
        private SecuritySchemeResolver $security,

        /** The builder naming the query parameters each action accepts. */
        private QueryParameterBuilder $queryParameters,

        /** The builder typing each path parameter from its route. */
        private PathParameterBuilder $pathParameters,

        /** The builder of each operation's error responses. */
        private ErrorResponseBuilder $errors,

        /** The builder applying what an action declares about its success. */
        private SuccessResponseBuilder $successResponse,

        /** The resolver reading whether a route requires If-Match or a JSON body. */
        private RouteMiddlewareResolver $middleware,

        /** The builder attaching the examples each action declares. */
        private DeclaredExampleBuilder $examples,
    ) {
        $this->domainServers = new DomainServerBuilder;
        $this->idempotency   = new IdempotencyBuilder($middleware);
    }

    /**
     * Build the paths object from the audience's routes, in route order.
     *
     * A later route claiming a path and verb replaces the earlier operation,
     * unless both answer on a domain through one controller action and build
     * the same operation apart from its servers, which then lists both. A form
     * omitting optional parameters may join an operation, never replace it.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>  $routes
     * @param  array<string, string>  $descriptions
     * @param  string  $audience
     * @param  list<array<string, mixed>>  $servers
     * @return array<string, array<string, array<string, mixed>>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ServerConfigurationException
     */
    public function build(array $routes, array $descriptions, string $audience, array $servers): array
    {
        $paths  = [];
        $claims = [];

        foreach ($routes as $route) {

            $resolved = [];
            $domain   = $this->domainServersOf($route, $servers, $audience);

            foreach ($route->verbs as $verb) {

                $path        = $route->form->path;
                $claim       = $claims[$path][$verb] ?? null;
                $conditional = in_array(strtoupper($verb), RequireIfMatch::METHODS, true);
                $bodied      = in_array(strtoupper($verb), RequireJsonBody::METHODS, true);
                $listing     = $verb === 'get';
                $operation   = $resolved[$conditional][$bodied][$listing] ??= $this->resolveOperation($route, $conditional, $bodied, $listing);

                $built = ['tags' => [$route->tag]] + $this->documentation($route, $verb, $descriptions) + $operation;

                if (!$this->takesOver($claim, $route, $built)) {
                    continue;
                }

                $hosts = $this->hostsOf($claim, $route, $built, $domain);

                $claims[$path][$verb] = [$route, $built, $hosts];
                $paths[$path][$verb]  = $hosts === [] ? $built : $built + ['servers' => $hosts];
            }
        }

        return $this->withExamples($paths, $claims, $audience);
    }

    /**
     * Attach each operation's declared examples, once every claim is settled so
     * that only surviving operations read theirs.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @param  array<string, array<string, array{\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute, array<string, mixed>, list<array<string, mixed>>}>>  $claims
     * @param  string  $audience
     * @return array<string, array<string, array<string, mixed>>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withExamples(array $paths, array $claims, string $audience): array
    {
        foreach ($claims as $path => $verbs) {
            foreach ($verbs as $verb => [$route]) {
                $paths[$path][$verb] = $this->examples->withExamples($paths[$path][$verb], $route, $verb, $audience);
            }
        }

        return $paths;
    }

    /**
     * Build the servers of a route answering on a domain, or none for any other
     * route.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  list<array<string, mixed>>  $servers
     * @param  string  $audience
     * @return list<array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ServerConfigurationException
     */
    private function domainServersOf(DocumentedRoute $route, array $servers, string $audience): array
    {
        if ($this->domainOf($route) === '') {
            return [];
        }

        return $this->domainServers->build($route, $this->pathParameters->hostVariables($route->route), $servers, $audience);
    }

    /**
     * Determine whether the route's operation takes the path and verb from the
     * earlier claim: a form omitting optional parameters only joins it.
     *
     * @param  array{\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute, array<string, mixed>, list<array<string, mixed>>}|null  $claim
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  array<string, mixed>  $operation
     * @return bool
     */
    private function takesOver(?array $claim, DocumentedRoute $route, array $operation): bool
    {
        return $claim === null || $route->form->full || $this->joins($claim, $route, $operation);
    }

    /**
     * Resolve the servers of the route's operation: the earlier claim's on its
     * path and verb followed by the route's own when the route joins it, else
     * the route's own.
     *
     * @param  array{\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute, array<string, mixed>, list<array<string, mixed>>}|null  $claim
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  array<string, mixed>  $operation
     * @param  list<array<string, mixed>>  $domain
     * @return list<array<string, mixed>>
     */
    private function hostsOf(?array $claim, DocumentedRoute $route, array $operation, array $domain): array
    {
        if ($claim === null || !$this->joins($claim, $route, $operation)) {
            return $domain;
        }

        return [...$claim[2], ...array_filter($domain, static fn (array $server): bool => !in_array($server, $claim[2], true))];
    }

    /**
     * Determine whether the route joins the earlier claim on its path and verb:
     * it answers on a domain through the claim's controller action and builds
     * the same operation apart from its servers.
     *
     * A claim without a domain lists no servers, so joining it replaces it.
     *
     * @param  array{\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute, array<string, mixed>, list<array<string, mixed>>}  $claim
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  array<string, mixed>  $operation
     * @return bool
     */
    private function joins(array $claim, DocumentedRoute $route, array $operation): bool
    {
        [$owner, $claimed] = $claim;

        return $claimed === $operation
            && $this->domainOf($route) !== ''
            && $route->controllerClass !== null
            && [$owner->controllerClass, $owner->action] === [$route->controllerClass, $route->action];
    }

    /**
     * Read the domain the route answers on, empty when it answers on any.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @return string
     */
    private function domainOf(DocumentedRoute $route): string
    {
        return (string) $route->route->getDomain();
    }

    /**
     * Resolve the summary, description and operationId of the route's operation
     * under the verb.
     *
     * A verb without its own description falls back to its route's primary
     * operationId, which every form of the route shares.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  string  $verb
     * @param  array<string, string>  $descriptions
     * @return array<string, string>
     */
    private function documentation(DocumentedRoute $route, string $verb, array $descriptions): array
    {
        $documentation = [];
        $id            = $route->operationIds[$verb] ?? null;
        $key           = $id !== null && array_key_exists($id, $descriptions) ? $id : $route->primaryOperationId;
        $description   = $descriptions[$key ?? ''] ?? '';

        if ($route->summary !== null) {
            $documentation['summary'] = $route->summary;
        }

        if ($description !== '') {
            $documentation['description'] = $description;
        }

        if ($id !== null) {
            $documentation['operationId'] = $id;
        }

        return $documentation;
    }

    /**
     * Resolve the operation object shared by the route's verbs that agree on
     * whether they are conditional, whether they send a body and whether they
     * list.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  bool  $conditional
     * @param  bool  $bodied
     * @param  bool  $listing
     * @return array<string, mixed>
     */
    private function resolveOperation(DocumentedRoute $route, bool $conditional, bool $bodied, bool $listing): array
    {
        $controllerClass = $route->controllerClass;
        $action          = $route->action;
        $resource        = $route->resource;

        [$contract, $queryParameters, $queryExceptions] = $this->contractOf($route, $listing);

        $idempotent  = $this->idempotency->accepts($route->route, $conditional || $bodied);
        $responses   = $contract ?? $this->declaredResponses($controllerClass, $action);
        $tagHeaders  = $this->tagHeaders($route, $contract !== null);
        $responses   = $this->successResponse->declare($responses, $controllerClass, $action, $this->idempotency->successHeaders($idempotent), $tagHeaders);
        $requestBody = array_intersect($route->verbs, self::BODY_VERBS) === []
            ? []
            : $this->requestBody->resolve($controllerClass, $action) ?? [];
        $bodyExceptions = $requestBody !== [] || ($resource !== null && in_array($action, ['store', 'update'], true)) ? [ValidationException::class] : [];

        $inputExceptions = [
            ...$bodyExceptions,
            ...$queryExceptions,
            ...$this->preconditionExceptions($route, $conditional),
            ...$this->jsonBodyExceptions($route, $bodied && $requestBody !== []),
            ...$this->idempotency->exceptions($route->route, $idempotent),
        ];

        $responses += $this->errors->build($controllerClass, $action, $route->route, $route->form, $inputExceptions);

        $headerParameters = [...($conditional ? $this->ifMatchParameters($responses) : []), ...$this->idempotency->parameters($route->route, $idempotent)];

        return $this->assembleOperation($responses, $route, $requestBody, $queryParameters, $headerParameters);
    }

    /**
     * Resolve the resource contract of the route's operation: its responses,
     * the query parameters it takes and the exceptions only they raise, none
     * where it answers with no content. The GET of an action listing a
     * registered resource is documented as that resource's index, and an action
     * declaring a single registered resource takes its shaping parameters.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  bool  $listing
     * @return array{array<int|string, array<string, mixed>>|null, list<array<string, mixed>>, list<class-string<\Throwable>>}
     */
    private function contractOf(DocumentedRoute $route, bool $listing): array
    {
        $action   = $route->action;
        $resource = $route->resource;
        $declared = $route->declared;

        if ($resource !== null && !$this->successResponse->replacesResource($route->controllerClass, $action, $resource['resource'], $action === 'index')) {
            $responses = $this->responsesForAction($action, self::SCHEMA_REF_PREFIX . $resource['schema']);
        } elseif ($declared !== null && $declared['collection'] && $listing) {
            [$responses, $resource, $action] = [$this->collectionResponse(self::SCHEMA_REF_PREFIX . $declared['schema']), $declared, 'index'];
        } elseif ($declared !== null && !$declared['collection']) {
            [$responses, $resource, $action] = [null, $declared, $action === 'show' ? 'show' : 'update'];
        } else {
            return [null, [], []];
        }

        if ($this->successResponse->hasNoContent($route->controllerClass, $route->action)) {
            return [$responses, [], []];
        }

        return [
            $responses,
            $this->queryParameters->referencesFor($action, $resource['model'], $resource['resource']),
            $this->queryParameters->exceptionsFor($action, $resource['model'], $resource['resource']),
        ];
    }

    /**
     * Build the entity-tag header a body of the action carries: that of a
     * single versioned resource, declared or kept from the resource contract.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  bool  $keepsContract
     * @return array<string, array{'$ref': string}>
     */
    private function tagHeaders(DocumentedRoute $route, bool $keepsContract): array
    {
        $contract = $keepsContract && in_array($route->action, ['show', 'store', 'update'], true) ? $route->resource : null;
        $item     = $route->declared ?? $contract;

        return $item !== null && !($item['collection'] ?? false) && is_a($item['model'], HasVersionColumn::class, true)
            ? $this->envelope->entityTagHeaders()
            : [];
    }

    /**
     * List the exceptions a conditional verb raises before its action runs.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  bool  $conditional
     * @return list<class-string<\Throwable>>
     */
    private function preconditionExceptions(DocumentedRoute $route, bool $conditional): array
    {
        return $conditional && $this->middleware->requiresIfMatch($route->route) ? [PreconditionRequiredException::class] : [];
    }

    /**
     * List the exceptions a verb sending a documented body raises before its
     * action runs.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  bool  $bodied
     * @return list<class-string<\Throwable>>
     */
    private function jsonBodyExceptions(DocumentedRoute $route, bool $bodied): array
    {
        return $bodied && $this->middleware->requiresJsonBody($route->route) ? [BadRequestException::class, UnsupportedMediaTypeException::class] : [];
    }

    /**
     * Build the If-Match header parameter of a conditional write, required
     * where its absence is refused and optional where a mismatch is.
     *
     * @param  array<int|string, mixed>  $responses
     * @return list<array<string, mixed>>
     */
    private function ifMatchParameters(array $responses): array
    {
        $required = array_key_exists(428, $responses);

        if (!$required && !array_key_exists(412, $responses)) {
            return [];
        }

        return [[
            'name'        => HttpHeader::IF_MATCH->getName(),
            'in'          => 'header',
            'description' => 'The entity tag of the resource as last read. The write is refused with a 412 when the resource has changed since.',
            'required'    => $required,
            'schema'      => ['type' => 'string', 'pattern' => IfMatch::FIELD_PATTERN],
            'example'     => self::IF_MATCH_EXAMPLE,
        ]];
    }

    /**
     * Build the default success response of an action outside the resource
     * contract.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<int|string, array<string, mixed>>
     */
    private function declaredResponses(?string $controllerClass, string $action): array
    {
        return match ($action) {
            'store'   => ['201' => ['description' => 'The request succeeded and a resource was created.', ...$this->successResponse->body($controllerClass, $action)]],
            'destroy' => ['204' => ['description' => 'The request succeeded with no content.']],
            default   => ['200' => ['description' => 'The request succeeded.', ...$this->successResponse->body($controllerClass, $action)]],
        };
    }

    /**
     * Assemble the operation object shared by every verb of the route.
     *
     * @param  array<int|string, mixed>  $responses
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  array<string, mixed>  $requestBody
     * @param  array<int, array<string, mixed>>  $queryParameters
     * @param  array<int, array<string, mixed>>  $headerParameters
     * @return array<string, mixed>
     */
    private function assembleOperation(array $responses, DocumentedRoute $route, array $requestBody, array $queryParameters, array $headerParameters): array
    {
        $operation  = [];
        $parameters = array_merge($this->pathParameters->build($route->route, $route->form->parameters), $queryParameters, $headerParameters);

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        if ($requestBody !== []) {
            $operation['requestBody'] = $requestBody;
        }

        $operation['responses'] = $responses;
        $operation['security']  = $this->security->securityFor($route->route);

        return $operation;
    }

    /**
     * Map a REST action name to its resource response set.
     *
     * @param  string  $method
     * @param  string  $ref
     * @return array<int|string, array<string, mixed>>
     */
    private function responsesForAction(string $method, string $ref): array
    {
        return match ($method) {
            'index'  => $this->collectionResponse($ref),
            'show'   => $this->singleResponse('200', $ref, 'The requested resource.'),
            'store'  => $this->singleResponse('201', $ref, 'The newly created resource.'),
            'update' => $this->singleResponse('200', $ref, 'The updated resource.'),
            default  => ['204' => ['description' => 'The resource was deleted.']],
        };
    }

    /**
     * Build the collection response, offering both pagination shapes.
     *
     * A length-aware page also satisfies the open cursor envelope, hence anyOf.
     *
     * @param  string  $ref
     * @return array<int|string, array<string, mixed>>
     */
    private function collectionResponse(string $ref): array
    {
        return [
            '200' => [
                'description' => 'A paginated collection of resources. Length-aware by default; sending ?cursor or ?pagination=cursor returns the cursor shape.',
                'headers'     => $this->envelope->collectionHeaders(),
                'content'     => [
                    self::MEDIA_TYPE => [
                        'schema' => [
                            'anyOf' => [
                                $this->envelope->collectionEnvelope($ref),
                                $this->envelope->cursorCollectionEnvelope($ref),
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Build a single-resource response under the given status code.
     *
     * @param  string  $status
     * @param  string  $ref
     * @param  string  $description
     * @return array<int|string, array<string, mixed>>
     */
    private function singleResponse(string $status, string $ref, string $description): array
    {
        return [
            $status => [
                'description' => $description,
                'content'     => [
                    self::MEDIA_TYPE => ['schema' => $this->envelope->singleEnvelope($ref)],
                ],
            ],
        ];
    }
}
