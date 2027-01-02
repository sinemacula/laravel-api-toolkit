<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\Exceptions\ForbiddenException;
use SineMacula\ApiToolkit\Exceptions\InvalidInputException;
use SineMacula\ApiToolkit\Exceptions\NotFoundException;
use SineMacula\ApiToolkit\Exceptions\QueryTooExpensiveException;
use SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException;
use SineMacula\ApiToolkit\Http\Middleware\HandleIdempotencyKey;
use SineMacula\ApiToolkit\Http\Middleware\RequireIfMatch;
use SineMacula\ApiToolkit\Http\Middleware\RequireJsonBody;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassNameResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteMiddlewareResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RoutePathFormResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ThrowsErrorResolver;
use Tests\Concerns\CataloguesFixtureExceptions;
use Tests\Fixtures\Controllers\ClassAuthorizedController;
use Tests\Fixtures\Controllers\CustomActionController;
use Tests\Fixtures\Middleware\EnforceQuota;
use Tests\Fixtures\Middleware\RequireSubscription;
use Tests\Fixtures\OpenApi\CodelessApiException;
use Tests\Fixtures\OpenApi\PathErrorController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\PathReflectionGapController;
use Tests\Fixtures\OpenApi\PathResponseHeaderController;
use Tests\Fixtures\OpenApi\PathRouteFactsController;
use Tests\Fixtures\OpenApi\PaymentRequiredException;
use Tests\Fixtures\OpenApi\QuotaExceededException;
use Tests\Fixtures\OpenApi\SlowDownException;
use Tests\TestCase;

/**
 * Tests for the ErrorResponseBuilder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ErrorResponseBuilder::class)]
final class ErrorResponseBuilderTest extends TestCase
{
    use CataloguesFixtureExceptions;

    /** @var array<string, array<string, mixed>> The headers the toolkit's TooManyRequestsException declares */
    private const array RATE_LIMIT_HEADERS = [
        'Retry-After'           => ['description' => 'The number of seconds to wait before retrying.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
        'X-RateLimit-Limit'     => ['description' => 'The number of requests allowed in the current window.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
        'X-RateLimit-Remaining' => ['description' => 'The number of requests left in the current window.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
        'X-RateLimit-Reset'     => ['description' => 'The Unix timestamp at which the current window resets.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
    ];

    /** @var array<string, mixed> The Retry-After schema the toolkit's MaintenanceModeException declares */
    private const array MAINTENANCE_RETRY_AFTER_SCHEMA = ['anyOf' => [
        ['type' => 'integer', 'minimum' => 0],
        [
            'type'    => 'string',
            'pattern' => '^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$',
        ],
    ]];

    /** @var array<string, array<string, mixed>> The headers the fixture PaymentRequiredException declares */
    private const array PAYMENT_HEADERS = [
        'X-Upgrade-Url' => ['description' => 'The page where the subscription can be renewed.', 'schema' => ['type' => 'string']],
    ];

    /**
     * Set up each test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->catalogueFixtureExceptions();
    }

    /**
     * Test that each route fact documents its status with the example and
     * headers of the exception the handler answers with.
     *
     * @return void
     */
    public function testEachRouteFactDocumentsTheExceptionTheHandlerAnswersWith(): void
    {
        $route = $this->router()->post('users/{user}', [PathPlainController::class, 'report'])->middleware(['auth', 'can:update-user', 'throttle:60,1']);

        $responses = $this->build($route, [ValidationException::class]);

        self::assertSame([401, 403, 404, 422, 429, 500], array_keys($responses));
        self::assertSame($this->response('Unauthenticated.', ['Error10101']), $responses[401]);
        self::assertSame($this->response('Forbidden.', ['Error10102']), $responses[403]);
        self::assertSame($this->response('The requested resource does not exist.', ['Error10103']), $responses[404]);
        self::assertSame($this->response('The request failed validation.', ['Error10106']), $responses[422]);
        self::assertSame($this->response('Too many requests.', ['Error10107'], self::RATE_LIMIT_HEADERS), $responses[429]);
        self::assertSame($this->response('An unexpected server error occurred.', ['Error10001']), $responses[500]);
    }

    /**
     * Test that a route with no fact documents only the server error.
     *
     * @return void
     */
    public function testRouteWithoutFactsDocumentsOnlyTheServerError(): void
    {
        self::assertSame([500], array_keys($this->build($this->router()->get('public', [PathPlainController::class, 'index']))));
        self::assertSame([500], array_keys($this->build($this->router()->post('reports', [PathPlainController::class, 'report']))));
    }

    /**
     * Test that a throttled route without @throws tags still documents the
     * rate-limit headers and example.
     *
     * @return void
     */
    public function testThrottledRouteDocumentsTheRateLimitHeadersAndExample(): void
    {
        $responses = $this->build($this->router()->get('limited', [PathPlainController::class, 'report'])->middleware('throttle:60,1'));

        self::assertSame([429, 500], array_keys($responses));
        self::assertSame($this->response('Too many requests.', ['Error10107'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that unauthenticated is documented only behind auth middleware.
     *
     * @return void
     */
    public function testUnauthenticatedIsDocumentedOnlyBehindAuth(): void
    {
        self::assertSame([401, 500], array_keys($this->build($this->router()->get('private', [PathPlainController::class, 'report'])->middleware('auth'))));
        self::assertSame([403, 500], array_keys($this->build($this->router()->get('users', [PathFixtureController::class, 'index']))));
    }

    /**
     * Test that an authorization attribute documents the forbidden status.
     *
     * @return void
     */
    public function testAuthorizeAttributeDocumentsForbidden(): void
    {
        self::assertSame([403, 500], array_keys($this->build($this->router()->get('report', [PathRouteFactsController::class, 'report']))));
    }

    /**
     * Test that an action authorizing itself documents the forbidden status
     * though no gate is routed.
     *
     * @return void
     */
    public function testCustomAuthorizationDocumentsForbidden(): void
    {
        self::assertSame([403, 404, 500], array_keys($this->build($this->router()->post('users/{user}/lock', [CustomActionController::class, 'lock']))));
    }

    /**
     * Test that the custom actions of an authorized controller document the
     * forbidden status only when they declare a gate.
     *
     * @return void
     */
    public function testAuthorizedControllerCustomActionsDocumentForbiddenOnlyWhenGated(): void
    {
        $gated   = $this->build($this->router()->post('users/{user}/approve', [CustomActionController::class, 'approve']));
        $skipped = $this->build($this->router()->get('ping', [ClassAuthorizedController::class, 'ping']));
        $guarded = $this->build($this->router()->post('users/{user}/publish', [CustomActionController::class, 'publish']));

        self::assertSame([403, 404, 500], array_keys($gated));
        self::assertSame([500], array_keys($skipped));
        self::assertSame([404, 500], array_keys($guarded));
    }

    /**
     * Test that middleware group facts are resolved minus excluded members.
     *
     * @return void
     */
    public function testMiddlewareGroupFactsAreResolved(): void
    {
        $this->router()->middlewareGroup('facts', ['auth', 'throttle:60,1']);

        $grouped     = $this->router()->get('grouped', [PathPlainController::class, 'report'])->middleware('facts');
        $unthrottled = $this->router()->get('unthrottled', [PathPlainController::class, 'index'])->middleware('facts')->withoutMiddleware('throttle:60,1');

        self::assertSame([401, 429, 500], array_keys($this->build($grouped)));
        self::assertSame([401, 500], array_keys($this->build($unthrottled)));
    }

    /**
     * Test that a closure route documents only its route facts.
     *
     * @return void
     */
    public function testClosureRouteDocumentsItsRouteFacts(): void
    {
        $route = $this->router()->get('items/{item}', static fn (): null => null)->middleware('auth');

        self::assertSame([401, 404, 500], array_keys($this->build($route)));
    }

    /**
     * Test that a path form omitting an optional parameter infers a 404 only
     * when the request still binds a parameter, through its path, its domain or
     * a default.
     *
     * @return void
     */
    public function testFormOmittingAnOptionalParameterInfersA404OnlyWhenItStillBinds(): void
    {
        $route = fn (string $uri): Route => $this->router()->get($uri, [PathPlainController::class, 'report']);

        self::assertSame([500], array_keys($this->build($route('reports/{period?}'), shortest: true)));
        self::assertSame([404, 500], array_keys($this->build($route('{locale}/reports/{period?}'), shortest: true)));
        self::assertSame([404, 500], array_keys($this->build($route('reports/{period?}'))));
        self::assertSame([404, 500], array_keys($this->build($route('users/{user?}')->defaults('user', 1), shortest: true)));
        self::assertSame([500], array_keys($this->build($route('users/{user?}')->defaults('user', null), shortest: true)));
        self::assertSame([500], array_keys($this->build($route('users/{user?}')->defaults('format', 'json'), shortest: true)));
        self::assertSame([404, 500], array_keys($this->build($route('reports/{period?}')->domain('{account}.example.com'), shortest: true)));
    }

    /**
     * Test that a declared 404 is documented on a form binding no parameter.
     *
     * @return void
     */
    public function testDeclared404SurvivesOnAFormBindingNoParameter(): void
    {
        self::assertSame([403, 404, 500], array_keys($this->build($this->router()->get('users/{user?}', [PathFixtureController::class, 'show']), shortest: true)));
    }

    /**
     * Test that an action absent from its controller, or without a doc comment,
     * documents its route facts alone.
     *
     * @return void
     */
    public function testActionWithoutThrowsDocumentsItsRouteFactsAlone(): void
    {
        $absent  = $this->build($this->router()->delete('gaps/{gap}', [PathReflectionGapController::class, 'destroy'])->middleware('auth'));
        $comment = $this->build($this->router()->get('gaps', [PathReflectionGapController::class, 'index'])->middleware('auth'));

        self::assertSame([401, 403, 404, 500], array_keys($absent));
        self::assertSame($this->response('The requested resource does not exist.', ['Error10103']), $absent[404]);
        self::assertSame([401, 403, 500], array_keys($comment));
    }

    /**
     * Test that the action's thrown ApiExceptions are documented under their
     * statuses, in status order.
     *
     * @return void
     */
    public function testThrownApiExceptionsAreDocumentedInStatusOrder(): void
    {
        $responses = $this->build($this->router()->post('sign-in', [PathRouteFactsController::class, 'signIn']));

        self::assertSame([401, 403, 419, 429, 500], array_keys($responses));
        self::assertSame($this->response('Unauthenticated.', ['Error10101']), $responses[401]);
        self::assertSame($this->response('Forbidden.', ['Error10102']), $responses[403]);
        self::assertSame($this->response('Token mismatch.', ['Error10105']), $responses[419]);
        self::assertSame($this->response('Too many requests.', ['Error10107'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that a thrown status outside the baseline takes its status phrase.
     *
     * @return void
     */
    public function testThrownStatusOutsideTheBaselineTakesItsStatusPhrase(): void
    {
        $responses = $this->build($this->router()->post('users', [PathFixtureController::class, 'store']), [ValidationException::class]);

        self::assertSame([403, 409, 422, 500], array_keys($responses));
        self::assertSame($this->response('Conflict.', ['Error10108']), $responses[409]);
    }

    /**
     * Test that thrown exceptions sharing a status list each example.
     *
     * @return void
     */
    public function testThrownExceptionsSharingAStatusListEachExample(): void
    {
        $responses = $this->build($this->router()->get('errors/{error}', [PathErrorController::class, 'show']));

        self::assertSame($this->response('Service unavailable.', ['Error10112', 'Error10200'], [
            'Retry-After' => ['description' => 'The number of seconds to wait, or the HTTP date after which to retry.', 'schema' => self::MAINTENANCE_RETRY_AFTER_SCHEMA],
            'Refresh'     => ['description' => 'The number of seconds after which the client may reload.', 'schema' => ['type' => 'integer']],
        ]), $responses[503]);
        self::assertSame($this->response('The request failed validation.', ['Error10106']), $responses[422]);
    }

    /**
     * Test that the query cost refusal is documented beside the validation
     * failure, in input order.
     *
     * @return void
     */
    public function testQueryCostRefusalIsDocumentedBesideTheValidationFailure(): void
    {
        $route = $this->router()->get('users', [PathPlainController::class, 'index']);

        self::assertSame($this->response('The request failed validation.', ['Error10201']), $this->build($route, [QueryTooExpensiveException::class])[422]);
        self::assertSame(
            $this->response('The request failed validation.', ['Error10106', 'Error10201']),
            $this->build($route, [ValidationException::class, QueryTooExpensiveException::class])[422],
        );
    }

    /**
     * Test that input exceptions follow the action's thrown examples, and one
     * the action also throws, or one passed twice, lists one example.
     *
     * @return void
     */
    public function testInputExceptionsFollowTheThrownExamplesOnce(): void
    {
        $route = $this->router()->get('errors/{error}', [PathErrorController::class, 'show']);

        self::assertSame($this->response('The request failed validation.', ['Error10106', 'Error10201']), $this->build($route, [QueryTooExpensiveException::class])[422]);
        self::assertSame(
            $this->response('The request failed validation.', ['Error10106', 'Error10201']),
            $this->build($route, [ValidationException::class, QueryTooExpensiveException::class, ValidationException::class])[422],
        );
    }

    /**
     * Test that an input ApiException is documented as itself whatever the
     * exception map holds.
     *
     * @return void
     */
    public function testInputApiExceptionIsDocumentedAsItself(): void
    {
        config()->set('api-toolkit.exceptions.map', [\Throwable::class => ServiceUnavailableException::class, ValidationException::class => BadRequestException::class]);

        $route     = $this->router()->get('users', [PathPlainController::class, 'index']);
        $responses = $this->build($route, [ValidationException::class, QueryTooExpensiveException::class]);

        self::assertSame([400, 422, 503], array_keys($responses));
        self::assertSame($this->response('Bad request.', ['Error10100']), $responses[400]);
        self::assertSame($this->response('The request failed validation.', ['Error10201']), $responses[422]);
        self::assertSame($this->response('Too many requests.', ['Error10107'], [
            'retry-after'   => ['description' => 'The number of seconds until the quota resets.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
            'X-Quota-Reset' => ['schema' => ['type' => 'integer']],
        ]), $this->build($route, [QuotaExceededException::class])[429]);
    }

    /**
     * Test that a throws tag outside the API exception base is ignored.
     *
     * @return void
     */
    public function testNonApiThrowsAreIgnored(): void
    {
        self::assertSame([403, 404, 500], array_keys($this->build($this->router()->put('errors/{error}', [PathErrorController::class, 'update']))));
    }

    /**
     * Test that a thrown exception and a route fact on one status list both
     * examples.
     *
     * @return void
     */
    public function testThrownAndBaselineExceptionsOnOneStatusListBothExamples(): void
    {
        $responses = $this->build($this->router()->post('spend', [PathRouteFactsController::class, 'spend'])->middleware('throttle:60,1'));

        self::assertSame($this->response('Too many requests.', ['Error20002', 'Error10107'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that exceptions sharing a code list one example, and the thrown
     * declaration of a header wins over the baseline one.
     *
     * @return void
     */
    public function testExceptionsSharingACodeListOneExample(): void
    {
        $response = $this->build($this->router()->post('quota', [PathResponseHeaderController::class, 'quota'])->middleware('throttle:60,1'))[429];

        self::assertIsArray($response['headers']);
        self::assertIsArray($response['content']['application/json']['examples']);
        self::assertSame(['Error10107'], array_keys($response['content']['application/json']['examples']));
        self::assertSame(
            ['retry-after', 'X-Quota-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'],
            array_keys($response['headers']),
        );
        self::assertSame('The number of seconds until the quota resets.', $response['headers']['retry-after']['description']);
    }

    /**
     * Test that thrown exception headers, inherited ones too, are documented
     * and an exception declaring none adds none.
     *
     * @return void
     */
    public function testThrownExceptionHeadersAreDocumented(): void
    {
        $responses = $this->build($this->router()->post('sign-in', [PathResponseHeaderController::class, 'signIn']));

        self::assertSame($this->response('Too many requests.', ['Error10107'], [
            'Retry-After' => ['description' => 'The number of seconds to wait before retrying.', 'schema' => ['type' => 'integer']],
        ]), $responses[429]);
        self::assertSame($this->response('Conflict.', ['Error10108']), $responses[409]);
        self::assertStringNotContainsString('"headers"', (string) json_encode($this->build($this->router()->get('bare', [PathResponseHeaderController::class, 'bare']))));
    }

    /**
     * Test that a thrown exception without an error code, which the handler
     * cannot render, fails.
     *
     * @return void
     */
    public function testThrownExceptionWithoutACodeFails(): void
    {
        $this->expectException(ErrorCatalogueMismatchException::class);
        $this->expectExceptionMessage(sprintf(
            '[%s] declares no error code, so the handler cannot render it; give it a CODE constant.',
            CodelessApiException::class,
        ));

        $this->build($this->router()->post('release', [PathRouteFactsController::class, 'release']));
    }

    /**
     * Test that a status carrying one code references that code's envelope.
     *
     * @return void
     */
    public function testStatusCarryingOneCodeReferencesItsEnvelope(): void
    {
        $responses = $this->build($this->router()->get('users/{user}', [PathPlainController::class, 'report']));

        self::assertSame(['$ref' => '#/components/schemas/Error10103'], $responses[404]['content']['application/json']['schema']);
    }

    /**
     * Test that a status carrying several codes is any one of their envelopes,
     * ascending by code whatever order the examples follow.
     *
     * @return void
     */
    public function testStatusCarryingSeveralCodesIsAOneOfAscendingByCode(): void
    {
        $spend   = $this->build($this->router()->post('spend', [PathRouteFactsController::class, 'spend'])->middleware('throttle:60,1'))[429];
        $refused = $this->build($this->router()->get('users', [PathPlainController::class, 'index']), [ValidationException::class, QueryTooExpensiveException::class])[422];

        self::assertIsArray($spend['content']['application/json']['examples']);
        self::assertSame(['Error20002', 'Error10107'], array_keys($spend['content']['application/json']['examples']));
        self::assertSame(
            ['oneOf' => [['$ref' => '#/components/schemas/Error10107'], ['$ref' => '#/components/schemas/Error20002']]],
            $spend['content']['application/json']['schema'],
        );
        self::assertSame(
            ['oneOf' => [['$ref' => '#/components/schemas/Error10106'], ['$ref' => '#/components/schemas/Error10201']]],
            $refused['content']['application/json']['schema'],
        );
    }

    /**
     * Test that a code several sources share is referenced once.
     *
     * @return void
     */
    public function testCodeSharedBySeveralSourcesIsReferencedOnce(): void
    {
        $response = $this->build($this->router()->post('quota', [PathResponseHeaderController::class, 'quota'])->middleware('throttle:60,1'))[429];

        self::assertSame(['$ref' => '#/components/schemas/Error10107'], $response['content']['application/json']['schema']);
    }

    /**
     * Test that a route middleware's thrown ApiException is documented with its
     * example and headers.
     *
     * @return void
     */
    public function testRouteMiddlewareThrowsAreDocumented(): void
    {
        $responses = $this->build($this->router()->get('reports', [PathPlainController::class, 'report'])->middleware(RequireSubscription::class));

        self::assertSame([402, 500], array_keys($responses));
        self::assertSame($this->response('Payment required.', ['Error20003'], self::PAYMENT_HEADERS), $responses[402]);
    }

    /**
     * Test that middleware throws are read through a group and dropped with the
     * middleware.
     *
     * @return void
     */
    public function testMiddlewareThrowsFollowTheResolvedMiddleware(): void
    {
        $subscription = RequireSubscription::class . ':pro';

        $this->router()->middlewareGroup('billing', [$subscription]);

        $grouped  = $this->build($this->router()->get('reports', [PathPlainController::class, 'report'])->middleware('billing'));
        $excluded = $this->build($this->router()->get('free', [PathPlainController::class, 'index'])->middleware('billing')->withoutMiddleware($subscription));

        self::assertSame($this->response('Payment required.', ['Error20003'], self::PAYMENT_HEADERS), $grouped[402]);
        self::assertSame([500], array_keys($excluded));
    }

    /**
     * Test that a closure route documents its middleware throws.
     *
     * @return void
     */
    public function testClosureRouteDocumentsItsMiddlewareThrows(): void
    {
        $route = $this->router()->get('reports', static fn (): null => null)->middleware(RequireSubscription::class);

        self::assertSame([402, 500], array_keys($this->build($route)));
    }

    /**
     * Test that an invokable middleware's throws are documented.
     *
     * @return void
     */
    public function testInvokableMiddlewareThrowsAreDocumented(): void
    {
        $response = $this->build($this->router()->get('reports', [PathPlainController::class, 'report'])->middleware(EnforceQuota::class))[429];

        self::assertSame($this->response('Too many requests.', ['Error10107'], [
            'retry-after'   => ['description' => 'The number of seconds until the quota resets.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
            'X-Quota-Reset' => ['schema' => ['type' => 'integer']],
        ]), $response);
    }

    /**
     * Test that an exception the action and a middleware both name is
     * documented as the action alone documents it.
     *
     * @return void
     */
    public function testExceptionNamedByActionAndMiddlewareIsDocumentedOnce(): void
    {
        $alone   = $this->build($this->router()->post('quota', [PathResponseHeaderController::class, 'quota']));
        $guarded = $this->build($this->router()->post('quota', [PathResponseHeaderController::class, 'quota'])->middleware(EnforceQuota::class));

        self::assertSame($alone, $guarded);
    }

    /**
     * Test that the action's exception wins a header name over a middleware's
     * on a shared status.
     *
     * @return void
     */
    public function testActionExceptionWinsAHeaderOverAMiddlewareOne(): void
    {
        $response = $this->build($this->router()->post('sign-in', [PathResponseHeaderController::class, 'signIn'])->middleware(EnforceQuota::class))[429];

        self::assertSame($this->response('Too many requests.', ['Error10107'], [
            'Retry-After'   => ['description' => 'The number of seconds to wait before retrying.', 'schema' => ['type' => 'integer']],
            'X-Quota-Reset' => ['schema' => ['type' => 'integer']],
        ]), $response);
    }

    /**
     * Test that a middleware exception sharing the throttle status keeps the
     * rate-limit headers the handler forwards.
     *
     * @return void
     */
    public function testMiddlewareExceptionBesideTheThrottleKeepsTheForwardedHeaders(): void
    {
        $response = $this->build($this->router()->get('reports', [PathPlainController::class, 'report'])->middleware([EnforceQuota::class, 'throttle:60,1']))[429];

        self::assertIsArray($response['headers']);
        self::assertSame(
            ['retry-after', 'X-Quota-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'],
            array_keys($response['headers']),
        );
        self::assertSame('The number of seconds until the quota resets.', $response['headers']['retry-after']['description']);
    }

    /**
     * Test that framework middleware adds nothing beyond the route facts.
     *
     * @return void
     */
    public function testFrameworkMiddlewareAddsNothingBeyondTheFacts(): void
    {
        $route = $this->router()->get('users/{user}', [PathPlainController::class, 'report'])
            ->middleware(['auth', 'can:view,user', 'throttle:60,1', SubstituteBindings::class]);

        $responses = $this->build($route);

        self::assertSame([401, 403, 404, 429, 500], array_keys($responses));
        self::assertSame($this->response('Unauthenticated.', ['Error10101']), $responses[401]);
        self::assertSame($this->response('Forbidden.', ['Error10102']), $responses[403]);
        self::assertSame($this->response('Too many requests.', ['Error10107'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that middleware documented from its route fact is not read for its
     * throws, so its refusal stays off the verbs it lets through.
     *
     * @return void
     */
    public function testFactMiddlewareThrowsAreNotDocumented(): void
    {
        $route = $this->router()->get('reports', [PathPlainController::class, 'report'])->middleware([RequireIfMatch::class, RequireJsonBody::class, HandleIdempotencyKey::class]);

        self::assertSame([500], array_keys($this->build($route)));
    }

    /**
     * Test that global middleware throws are not documented.
     *
     * @return void
     */
    public function testGlobalMiddlewareThrowsAreNotDocumented(): void
    {
        assert($this->app !== null);

        /** @var \Illuminate\Foundation\Http\Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);

        $kernel->pushMiddleware(RequireSubscription::class);

        self::assertSame([500], array_keys($this->build($this->router()->get('reports', [PathPlainController::class, 'report']))));
    }

    /**
     * Test that a configured mapping moves a route fact to the status and
     * example of its target.
     *
     * @return void
     */
    public function testConfiguredMappingMovesARouteFact(): void
    {
        config()->set('api-toolkit.exceptions.map', [ValidationException::class => BadRequestException::class]);

        $responses = $this->build($this->router()->post('reports', [PathPlainController::class, 'report']), [ValidationException::class]);

        self::assertSame([400, 500], array_keys($responses));
        self::assertSame($this->response('Bad request.', ['Error10100']), $responses[400]);
    }

    /**
     * Test that remapping the throttle keeps the rate-limit headers the handler
     * forwards.
     *
     * @return void
     */
    public function testRemappedThrottleKeepsTheForwardedHeaders(): void
    {
        config()->set('api-toolkit.exceptions.map', [ThrottleRequestsException::class => SlowDownException::class]);

        $responses = $this->build($this->router()->get('limited', [PathPlainController::class, 'report'])->middleware('throttle:60,1'));

        self::assertSame($this->response('Too many requests.', ['Error20002'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that a remapped throttle keeps the forwarded headers when the
     * action's throws tags name its target too.
     *
     * @return void
     */
    public function testRemappedThrottleThrownByTheActionKeepsTheForwardedHeaders(): void
    {
        config()->set('api-toolkit.exceptions.map', [ThrottleRequestsException::class => SlowDownException::class]);

        $responses = $this->build($this->router()->post('spend', [PathRouteFactsController::class, 'spend'])->middleware('throttle:60,1'));

        self::assertSame($this->response('Too many requests.', ['Error20002'], self::RATE_LIMIT_HEADERS), $responses[429]);
    }

    /**
     * Test that a remapped throttle target declaring a forwarded header wins
     * it.
     *
     * @return void
     */
    public function testRemappedThrottleTargetDeclaringAForwardedHeaderWinsIt(): void
    {
        config()->set('api-toolkit.exceptions.map', [ThrottleRequestsException::class => QuotaExceededException::class]);

        $response = $this->build($this->router()->get('limited', [PathPlainController::class, 'report'])->middleware('throttle:60,1'))[429];

        self::assertIsArray($response['headers']);
        self::assertSame(
            ['retry-after', 'X-Quota-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'],
            array_keys($response['headers']),
        );
        self::assertSame('The number of seconds until the quota resets.', $response['headers']['retry-after']['description']);
    }

    /**
     * Test that a Throwable mapping replaces the server error.
     *
     * @return void
     */
    public function testThrowableMappingReplacesTheServerError(): void
    {
        config()->set('api-toolkit.exceptions.map', [\Throwable::class => ServiceUnavailableException::class, AuthenticationException::class => BadRequestException::class]);

        $responses = $this->build($this->router()->get('private', [PathPlainController::class, 'report'])->middleware('auth'));

        self::assertSame([400, 503], array_keys($responses));
        self::assertSame($this->response('Service unavailable.', ['Error10112']), $responses[503]);
    }

    /**
     * Test that only the envelopes of the referenced codes are built, ordered
     * by code.
     *
     * @return void
     */
    public function testEnvelopeSchemasAreBuiltForTheReferencedCodesInCodeOrder(): void
    {
        $route = $this->router()->get('users', [PathPlainController::class, 'index']);
        $paths = ['/users' => ['get' => ['responses' => $this->build($route, [QueryTooExpensiveException::class, ValidationException::class])]]];

        self::assertSame(['Error10001', 'Error10106', 'Error10201'], array_keys($this->builder()->buildEnvelopeSchemas($paths)));
        self::assertSame([], $this->builder()->buildEnvelopeSchemas([]));
    }

    /**
     * Test that each envelope is titled by its code's name, pins its code and
     * types its meta as declared, else as an open object.
     *
     * @return void
     */
    public function testEnvelopeSchemaPinsTheCodeAndTypesTheDeclaredMeta(): void
    {
        $route   = $this->router()->get('users', [PathPlainController::class, 'index'])->middleware('can:update-user');
        $schemas = $this->builder()->buildEnvelopeSchemas(['/users' => ['get' => ['responses' => $this->build($route, [ValidationException::class])]]]);

        self::assertSame($this->envelope(10001, 'Unknown Error', ['type' => 'object', 'additionalProperties' => true]), $schemas['Error10001']);
        self::assertSame($this->envelope(10102, 'Forbidden', ForbiddenException::metaSchema()), $schemas['Error10102']);
        self::assertSame($this->envelope(10106, 'Invalid Input', InvalidInputException::metaSchema()), $schemas['Error10106']);
    }

    /**
     * Test that merged errors whose status no response answers each add their
     * own response, the responses kept in status order.
     *
     * @return void
     */
    public function testMergedErrorsAddTheResponsesOfNewStatuses(): void
    {
        $success   = ['description' => 'The request succeeded.'];
        $responses = $this->builder()->merge([500 => $this->response('An unexpected server error occurred.', ['Error10001']), 200 => $success], [
            UnsupportedApiVersionException::class,
            RetiredApiVersionException::class,
            PaymentRequiredException::class,
            NotFoundException::class,
        ]);

        self::assertSame([200, 400, 402, 404, 410, 500], array_keys($responses));
        self::assertSame($success, $responses[200]);
        self::assertSame($this->response('Bad request.', ['Error10203']), $responses[400]);
        self::assertSame($this->response('Payment required.', ['Error20003'], self::PAYMENT_HEADERS), $responses[402]);
        self::assertSame($this->response('The requested resource does not exist.', ['Error10103']), $responses[404]);
        self::assertSame($this->response('Gone.', ['Error10204']), $responses[410]);
        self::assertSame($this->response('An unexpected server error occurred.', ['Error10001']), $responses[500]);
    }

    /**
     * Test that a merged error whose status a response answers joins it as one
     * more envelope, after those it holds, beside their examples, unless it
     * holds that envelope already.
     *
     * @return void
     */
    public function testMergedErrorsJoinTheResponseOfTheirStatus(): void
    {
        $responses = $this->builder()->merge([400 => $this->response('Bad request.', ['Error10101', 'Error10203'])], [
            UnsupportedApiVersionException::class,
            ApiVersionRequiredException::class,
        ]);

        self::assertSame([
            'description' => 'Bad request.',
            'content'     => [
                'application/json' => [
                    'schema' => ['oneOf' => [
                        ['$ref' => '#/components/schemas/Error10101'],
                        ['$ref' => '#/components/schemas/Error10203'],
                        ['$ref' => '#/components/schemas/Error10202'],
                    ]],
                    'examples' => [
                        'Error10101' => ['$ref' => '#/components/examples/Error10101'],
                        'Error10203' => ['$ref' => '#/components/examples/Error10203'],
                        'Error10202' => ['$ref' => '#/components/examples/Error10202'],
                    ],
                ],
            ],
        ], $responses[400]);

        $responses = $this->builder()->merge([400 => $this->response('Bad request.', ['Error10101'])], [UnsupportedApiVersionException::class]);

        self::assertSame($this->response('Bad request.', ['Error10101', 'Error10203']), $responses[400]);
    }

    /**
     * Test that a merged error joining a response without a body becomes its
     * body, and its headers join those the response declares, theirs winning.
     *
     * @return void
     */
    public function testMergedErrorJoiningABodilessResponseBecomesItsBody(): void
    {
        $declared  = ['X-Upgrade-Url' => ['description' => 'Where to renew.']];
        $responses = $this->builder()->merge([402 => ['description' => 'Pay.', 'headers' => $declared]], [PaymentRequiredException::class]);

        self::assertSame(['description' => 'Pay.', 'headers' => $declared, 'content' => [
            'application/json' => [
                'schema'   => ['$ref' => '#/components/schemas/Error20003'],
                'examples' => ['Error20003' => ['$ref' => '#/components/examples/Error20003']],
            ],
        ]], $responses[402]);

        $responses = $this->builder()->merge([402 => ['description' => 'Pay.']], [PaymentRequiredException::class]);

        self::assertSame(self::PAYMENT_HEADERS, $responses[402]['headers']);
        self::assertNull($this->builder()->merge([400 => ['description' => 'Bad request.']], [UnsupportedApiVersionException::class])[400]['headers'] ?? null);
    }

    /**
     * Build the expected envelope of an error code.
     *
     * @param  int  $code
     * @param  string  $title
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function envelope(int $code, string $title, array $meta): array
    {
        return [
            'title'      => $title,
            'type'       => 'object',
            'properties' => [
                'error' => [
                    'type'       => 'object',
                    'properties' => [
                        'status' => ['type' => 'integer'],
                        'code'   => ['type' => 'integer', 'const' => $code],
                        'title'  => ['type' => 'string'],
                        'detail' => [
                            'type'        => 'string',
                            'description' => 'Explains this occurrence: the code\'s catalogue text, or the detail the error was raised with, such as a policy denial\'s message.',
                        ],
                        'meta' => $meta,
                    ],
                    'required' => ['status', 'code', 'detail'],
                ],
            ],
            'required' => ['error'],
        ];
    }

    /**
     * Build the error responses of the given route on its longest path form, or
     * its shortest.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @param  list<class-string<\Throwable>>  $inputExceptions
     * @param  bool  $shortest
     * @return array<int, array<string, mixed>>
     */
    private function build(Route $route, array $inputExceptions = [], bool $shortest = false): array
    {
        /** @var class-string|null $controllerClass */
        $controllerClass = $route->getControllerClass();
        $forms           = (new RoutePathFormResolver)->resolve($route);

        return $this->builder()->build($controllerClass, $route->getActionMethod(), $route, $forms[$shortest ? 0 : count($forms) - 1], $inputExceptions);
    }

    /**
     * Build the expected error response.
     *
     * @param  string  $description
     * @param  list<string>  $examples
     * @param  array<string, array<string, mixed>>  $headers
     * @return array<string, mixed>
     */
    private function response(string $description, array $examples, array $headers = []): array
    {
        $names = $examples;

        sort($names);

        $references = array_map(static fn (string $name): array => ['$ref' => '#/components/schemas/' . $name], $names);
        $media      = ['schema' => count($references) === 1 ? $references[0] : ['oneOf' => $references]];
        $response   = ['description' => $description];

        foreach ($examples as $name) {
            $media['examples'][$name] = ['$ref' => '#/components/examples/' . $name];
        }

        if ($headers !== []) {
            $response['headers'] = $headers;
        }

        return [...$response, 'content' => ['application/json' => $media]];
    }

    /**
     * Build an error response builder over the application's catalogue and
     * exception map.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\ErrorResponseBuilder
     */
    private function builder(): ErrorResponseBuilder
    {
        assert($this->app !== null);

        /** @var \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue $catalogue */
        $catalogue = $this->app->make(MetadataCatalogue::class);

        return new ErrorResponseBuilder(
            new RouteMiddlewareResolver($this->router()),
            new ThrowsErrorResolver(new ClassNameResolver),
            new ResponseHeaderResolver,
            new ErrorExampleBuilder($catalogue),
            ExceptionMap::fromConfig(),
        );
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
