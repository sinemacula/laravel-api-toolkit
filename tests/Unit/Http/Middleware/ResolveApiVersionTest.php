<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Middleware;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\ApiException;
use SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException;
use SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException;
use SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\Contracts\ResolvesPinnedApiVersion;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Fixtures\Controllers\TestingController;
use Tests\Fixtures\Versioning\DecodeMetaString;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\Fixtures\Versioning\RenameUserFullName;
use Tests\Fixtures\Versioning\RenameUserName;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the API version negotiation middleware.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResolveApiVersion::class)]
final class ResolveApiVersionTest extends TestCase
{
    /** @var list<\Illuminate\Http\Request> The requests the pin resolver was asked about */
    private array $pinRequests = [];

    /**
     * Set up a registry of a retired, a deprecated, a scheduled deprecation, a
     * current and a staged version, the newer two changing requests, with
     * routes in and outside the api group.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-06-01 12:00:00', 'UTC'));

        Config::set('api-toolkit.versioning.versions', [
            ['date' => '2026-01-01', 'retired' => true],
            ['date' => '2026-06-01', 'deprecated_at' => '2027-01-01', 'sunset_at' => '2027-12-01', 'guide' => 'https://example.com/migrating'],
            ['date' => '2027-01-01', 'changes' => [RemoveLegacyReports::class, RenameUserFullName::class], 'deprecated_at' => '2027-09-01'],
            ['date' => '2027-03-01', 'changes' => [RenameUserName::class], 'sunset_at' => '2029-01-01', 'guide' => 'https://example.com/unused'],
            ['date' => '2028-01-01', 'changes' => [DecodeMetaString::class]],
        ]);

        $router = $this->router();

        $router->middlewareGroup('partner', ['api']);
        $router->middlewareGroup('cycle', ['loop']);
        $router->middlewareGroup('loop', ['cycle']);
        $router->middlewareGroup('admin', ['web', 'web', 'api']);
        Route::middleware('api')->get('/users', static fn (): string => 'users')->name('users.index');
        Route::middleware('api')->options('/users', static fn (): string => 'options');
        Route::middleware('api')->post('/imports', static fn (): string => 'imported');
        Route::middleware('api')->get('/reports/legacy', static fn (): string => 'legacy')->name('reports.legacy');
        Route::middleware('api')->get('/reports/archive', [TestingController::class, 'legacy']);
        Route::middleware('partner')->get('/partners', static fn (): string => 'partners');
        Route::middleware('api')->withoutMiddleware('api')->get('/open', static fn (): string => 'open');
        Route::middleware('partner')->withoutMiddleware('partner')->get('/partners/open', static fn (): string => 'open');
        Route::middleware(['api', 'partner'])->withoutMiddleware('partner')->get('/partners/closed', static fn (): string => 'closed');
        Route::middleware('web')->get('/home', static fn (): string => 'home');
        Route::middleware(['web', 'api'])->get('/dashboard', static fn (): string => 'dashboard');
        Route::middleware('cycle')->get('/cycle', static fn (): string => 'cycle');
        Route::middleware('admin')->get('/admin', static fn (): string => 'admin');
        Route::get('/up', static fn (): string => 'up');
    }

    /**
     * Test that the header selects the version in effect for the request and
     * names it on the response, merged into Vary.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testHeaderSelectsTheVersion(): void
    {
        $headers  = ['Vary' => 'Origin', 'Cache-Control' => 'public, max-age=60'];
        $response = $this->handle($this->request('/users', '2027-03-01'), static fn (): SymfonyResponse => new Response(ApiVersion::current()->date, 200, $headers));

        self::assertSame('2027-03-01', $response->getContent());
        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
        self::assertSame(['Origin', 'Api-Version'], $response->getVary());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
    }

    /**
     * Test that the version is read from the configured header.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testVersionIsReadFromTheConfiguredHeader(): void
    {
        Config::set('api-toolkit.versioning.header', 'X-Api-Version');

        $request = Request::create('/users', server: ['HTTP_X_API_VERSION' => '2027-03-01']);

        $response = $this->handle($request);

        self::assertSame('2027-03-01', $response->headers->get('X-Api-Version'));
        self::assertFalse($response->headers->has('Api-Version'));
        self::assertSame(['X-Api-Version'], $response->getVary());
    }

    /**
     * Test that the header wins over the caller's pinned version, which is not
     * consulted.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testHeaderWinsOverThePinnedVersion(): void
    {
        $this->pin('2026-06-01');

        $response = $this->handle($this->request('/users', '2027-03-01'));

        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
        self::assertSame([], $this->pinRequests);
    }

    /**
     * Test that without the header the caller's pinned version is used, the
     * resolver seeing the request itself, and the response is kept from shared
     * caches.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testPinnedVersionIsUsedWithoutTheHeader(): void
    {
        Config::set('api-toolkit.versioning.fallback', '2026-06-01');

        $this->pin('2027-01-01');

        $request  = $this->request('/users');
        $response = $this->handle($request, static fn (): SymfonyResponse => new Response('', 200, ['Cache-Control' => 'public, max-age=60']));

        self::assertSame('2027-01-01', $response->headers->get('Api-Version'));
        self::assertSame([$request], $this->pinRequests);
        self::assertSame('max-age=60, private', $response->headers->get('Cache-Control'));
    }

    /**
     * Test that a request with no header and no pin uses the fallback, kept
     * from shared caches.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testFallbackIsUsedWithoutTheHeaderOrAPin(): void
    {
        Config::set('api-toolkit.versioning.fallback', '2027-03-01');

        $this->pin(null);

        $response = $this->handle($this->request('/users'), static fn (): SymfonyResponse => new Response('', 200, ['Cache-Control' => 's-maxage=60']));

        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
        self::assertTrue($response->headers->getCacheControlDirective('private'));
    }

    /**
     * Test that a response private only in some of its headers is made wholly
     * private when its version did not come from the header.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testQualifiedPrivateResponseIsMadeWhollyPrivate(): void
    {
        Config::set('api-toolkit.versioning.fallback', '2027-03-01');

        $response = $this->handle($this->request('/users'), static fn (): SymfonyResponse => new Response('', 200, ['Cache-Control' => 'private="Set-Cookie", max-age=60']));

        self::assertSame('max-age=60, private', $response->headers->get('Cache-Control'));
    }

    /**
     * Test that a response already private to its caller keeps its cache policy
     * when the version was not named.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testPrivateResponseKeepsItsCachePolicy(): void
    {
        Config::set('api-toolkit.versioning.fallback', '2027-03-01');

        $response = $this->handle($this->request('/users'));

        self::assertSame('no-cache, private', $response->headers->get('Cache-Control'));
    }

    /**
     * Test that a request with no header, pin or fallback is refused, kept from
     * every cache.
     *
     * @return void
     */
    public function testRequestWithoutAnyVersionIsRefused(): void
    {
        $this->assertRefusedWith(ApiVersionRequiredException::class, $this->request('/users'));
    }

    /**
     * Provide header values that select no version.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function unsupportedHeaderProvider(): iterable
    {
        yield 'malformed' => [['latest']];
        yield 'empty' => [['']];
        yield 'unpublished' => [['2027-03-02']];
        yield 'staged' => [['2028-01-01']];
        yield 'two values' => [['2027-03-01', '2027-03-01']];
    }

    /**
     * Test that a header naming no released, published version is refused, kept
     * from every cache, before the request goes on.
     *
     * @param  list<string>  $values
     * @return void
     */
    #[DataProvider('unsupportedHeaderProvider')]
    public function testUnsupportedHeaderIsRefused(array $values): void
    {
        $request = Request::create('/users');
        $request->headers->set('Api-Version', $values);

        $this->assertRefusedWith(UnsupportedApiVersionException::class, $request);
    }

    /**
     * Test that a header naming a retired version is refused as gone.
     *
     * @return void
     */
    public function testRetiredHeaderIsGone(): void
    {
        $this->assertRefusedWith(RetiredApiVersionException::class, $this->request('/users', '2026-01-01'));
    }

    /**
     * Test that a caller pinned to a retired version is refused as gone.
     *
     * @return void
     */
    public function testRetiredPinIsGone(): void
    {
        $this->pin('2026-01-01');

        $this->assertRefusedWith(RetiredApiVersionException::class, $this->request('/users'));
    }

    /**
     * Provide assigned versions no client may be served.
     *
     * @return iterable<string, array{string}>
     */
    public static function unreleasedAssignmentProvider(): iterable
    {
        yield 'unpublished' => ['2027-03-02'];
        yield 'staged' => ['2028-01-01'];
    }

    /**
     * Test that a pin naming an unpublished or staged version is a server
     * fault, not the client's.
     *
     * @param  string  $date
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    #[DataProvider('unreleasedAssignmentProvider')]
    public function testUnreleasedPinIsAServerFault(string $date): void
    {
        $this->pin($date);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('The API version [%s] assigned to a request is not a released, published version.', $date));

        $this->handle($this->request('/users'));
    }

    /**
     * Test that a fallback naming an unpublished or staged version is a server
     * fault, not the client's.
     *
     * @param  string  $date
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    #[DataProvider('unreleasedAssignmentProvider')]
    public function testUnreleasedFallbackIsAServerFault(string $date): void
    {
        Config::set('api-toolkit.versioning.fallback', $date);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('The API version [%s] assigned to a request is not a released, published version.', $date));

        $this->handle($this->request('/users'));
    }

    /**
     * Provide requests that do not negotiate a version.
     *
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function unnegotiatedRequestProvider(): iterable
    {
        yield 'a web route' => ['GET', '/home', []];
        yield 'a route in no group' => ['GET', '/up', []];
        yield 'a route excluding the group' => ['GET', '/open', []];
        yield 'a route excluding the group nesting it' => ['GET', '/partners/open', []];
        yield 'a route naming the group and excluding a group nesting it' => ['GET', '/partners/closed', []];
        yield 'a route in groups nesting each other' => ['GET', '/cycle', []];
        yield 'an unmatched path' => ['GET', '/missing', []];
        yield 'a method the route does not allow' => ['GET', '/imports', []];
        yield 'a CORS preflight' => ['OPTIONS', '/users', ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']];
    }

    /**
     * Test that a request outside the versioned group passes untouched, even
     * with a header that would be refused.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  array<string, string>  $server
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    #[DataProvider('unnegotiatedRequestProvider')]
    public function testRequestOutsideTheGroupPassesUntouched(string $method, string $uri, array $server): void
    {
        $request = Request::create($uri, $method, server: [...$server, 'HTTP_API_VERSION' => 'latest']);

        $response = $this->handle($request);

        self::assertSame('passed', $response->getContent());
        self::assertFalse($response->headers->has('Api-Version'));
        self::assertSame([], $response->getVary());
        self::assertFalse($request->attributes->has(ApiVersion::class));
    }

    /**
     * Test that an OPTIONS request that is not a preflight is negotiated.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testOptionsRequestThatIsNotAPreflightIsNegotiated(): void
    {
        $response = $this->handle(Request::create('/users', 'OPTIONS', server: ['HTTP_API_VERSION' => '2027-03-01']));

        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
    }

    /**
     * Test that a request asking for a preflight's header by another method is
     * negotiated.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testPreflightHeaderOnAnotherMethodIsNegotiated(): void
    {
        $response = $this->handle(Request::create('/users', server: ['HTTP_API_VERSION' => '2027-03-01', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']));

        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
    }

    /**
     * Test that a route naming the versioned group after another group, even
     * one listed twice, is negotiated.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRouteNamingTheGroupAfterAnotherIsNegotiated(): void
    {
        self::assertSame('2027-03-01', $this->handle($this->request('/dashboard', '2027-03-01'))->headers->get('Api-Version'));
        self::assertSame('2027-03-01', $this->handle($this->request('/admin', '2027-03-01'))->headers->get('Api-Version'));
    }

    /**
     * Test that a route in a group nesting the versioned group is negotiated.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRouteInANestingGroupIsNegotiated(): void
    {
        $response = $this->handle($this->request('/partners', '2027-03-01'));

        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
    }

    /**
     * Test that a route is negotiated in whichever group is configured.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testConfiguredGroupIsNegotiated(): void
    {
        Config::set('api-toolkit.versioning.group', 'web');

        self::assertSame('2027-03-01', $this->handle($this->request('/home', '2027-03-01'))->headers->get('Api-Version'));
        self::assertFalse($this->handle($this->request('/users', 'latest'))->headers->has('Api-Version'));
    }

    /**
     * Test that a deprecated version's responses announce the deprecation, the
     * sunset and the migration guide beside any existing link.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testDeprecatedVersionAnnouncesItsLifecycle(): void
    {
        $headers  = ['Link' => '<https://example.com/users?page=2>; rel="next"'];
        $response = $this->handle($this->request('/users', '2026-06-01'), static fn (): SymfonyResponse => new Response('', 200, $headers));

        self::assertSame('@1798761600', $response->headers->get('Deprecation'));
        self::assertSame('Wed, 01 Dec 2027 00:00:00 GMT', $response->headers->get('Sunset'));
        self::assertSame(['<https://example.com/users?page=2>; rel="next"', '<https://example.com/migrating>; rel="deprecation"'], $response->headers->all('Link'));
    }

    /**
     * Test that a deprecation scheduled for a later date is announced ahead,
     * without a sunset or guide it does not declare.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testScheduledDeprecationIsAnnouncedAhead(): void
    {
        $response = $this->handle($this->request('/users', '2027-01-01'));

        self::assertSame('@1819756800', $response->headers->get('Deprecation'));
        self::assertFalse($response->headers->has('Sunset'));
        self::assertFalse($response->headers->has('Link'));
    }

    /**
     * Test that a version that is not deprecated announces its sunset but no
     * deprecation or guide.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testUndeprecatedVersionAnnouncesNoDeprecation(): void
    {
        $response = $this->handle($this->request('/users', '2027-03-01'));

        self::assertFalse($response->headers->has('Deprecation'));
        self::assertFalse($response->headers->has('Link'));
        self::assertSame('Mon, 01 Jan 2029 00:00:00 GMT', $response->headers->get('Sunset'));
    }

    /**
     * Provide the removed operations, by route name and by controller action,
     * with the versions on and after the removal.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function removedOperationProvider(): iterable
    {
        foreach (['2027-01-01', '2027-03-01'] as $date) {
            yield 'by name on ' . $date => ['/reports/legacy', $date];
            yield 'by action on ' . $date => ['/reports/archive', $date];
        }
    }

    /**
     * Test that an operation removed by the version or an older one is not
     * found, still described under the version.
     *
     * @param  string  $uri
     * @param  string  $date
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    #[DataProvider('removedOperationProvider')]
    public function testRemovedOperationIsNotFound(string $uri, string $date): void
    {
        $response = $this->handle($this->request($uri, $date));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame($date, $response->headers->get('Api-Version'));
    }

    /**
     * Test that an operation is still served to the versions before its
     * removal.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRemovedOperationIsServedBeforeItsRemoval(): void
    {
        $response = $this->handle($this->request('/reports/archive', '2026-06-01'));

        self::assertSame('passed', $response->getContent());
    }

    /**
     * Test that a request is upgraded by every change newer than its version to
     * its operation, before it goes on.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRequestIsUpgradedByEveryNewerChangeToItsOperation(): void
    {
        $request = $this->jsonRequest('GET', '/users?order=full_name:desc', '2026-06-01', ['full_name' => 'Ada', 'meta' => '{"tier":1}']);

        $this->handle($request, static function (Request $request): SymfonyResponse {
            self::assertSame(['meta' => ['tier' => 1], 'name' => 'Ada'], $request->json()->all());
            self::assertSame(['order' => 'name:desc'], $request->query->all());

            return new Response('upgraded');
        });

        self::assertSame(['order' => 'full_name:desc'], VersionedRequest::clientQuery($request));
    }

    /**
     * Test that the changes upgrading a request run oldest first.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testChangesUpgradeTheRequestOldestFirst(): void
    {
        foreach ([RenameUserFullName::class, DecodeMetaString::class] as $class) {
            $this->app?->instance($class, $this->recordingChange($class));
        }

        $request = $this->jsonRequest('GET', '/users', '2026-06-01', []);

        $this->handle($request);

        self::assertSame([RenameUserFullName::class, DecodeMetaString::class], $request->json('upgraded_by'));
    }

    /**
     * Test that a request is upgraded only by the changes newer than its
     * version, a staged one included.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRequestIsUpgradedOnlyByNewerChanges(): void
    {
        $request = $this->jsonRequest('GET', '/users', '2027-01-01', ['full_name' => 'Ada', 'meta' => '{}']);

        $this->handle($request);

        self::assertSame(['full_name' => 'Ada', 'meta' => []], $request->json()->all());
    }

    /**
     * Test that a change leaves the operations it does not name untouched,
     * while one naming every operation upgrades them all.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testChangeUpgradesOnlyTheOperationsItNames(): void
    {
        $request = $this->jsonRequest('POST', '/imports?order=full_name', '2026-06-01', ['full_name' => 'Ada', 'meta' => '{"tier":1}']);

        $this->handle($request);

        self::assertSame(['full_name' => 'Ada', 'meta' => ['tier' => 1]], $request->json()->all());
        self::assertSame(['order' => 'full_name'], $request->query->all());
    }

    /**
     * Test that a request no newer change to its operation upgrades is left as
     * the client sent it.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRequestNoChangeUpgradesIsLeftAsSent(): void
    {
        Config::set('api-toolkit.versioning.versions.4.changes', []);

        $request = $this->request('/users?order=full_name', '2027-01-01');

        $this->handle($request);

        self::assertFalse($request->attributes->has(VersionedRequest::class));
        self::assertSame(['order' => 'full_name'], VersionedRequest::clientQuery($request));
    }

    /**
     * Test that an upgrade refusing the request answers in the requesting
     * version, unreported, without the request going on.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRejectedUpgradeIsRenderedUnderTheVersion(): void
    {
        Exceptions::fake();

        $request  = $this->jsonRequest('GET', '/users', '2027-03-01', ['meta' => '1']);
        $response = $this->handle($request, static fn (): never => self::fail('The request went on.'));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
        self::assertSame(['Api-Version'], $response->getVary());

        Exceptions::assertNotReported(UpgradeRejectedException::class);
    }

    /**
     * Test that an upgrade failing otherwise is reported and answers as a fault
     * in the requesting version, without the request going on.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testFailedUpgradeIsReportedAndRenderedUnderTheVersion(): void
    {
        Exceptions::fake();

        $request  = $this->jsonRequest('GET', '/users', '2027-03-01', ['meta' => '{']);
        $response = $this->handle($request, static fn (): never => self::fail('The request went on.'));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('2027-03-01', $response->headers->get('Api-Version'));
        self::assertInstanceOf(\JsonException::class, $response->exception);

        Exceptions::assertReported(\JsonException::class);
    }

    /**
     * Test that an operation the version removed is refused before any change
     * upgrades its request.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testRemovedOperationIsRefusedBeforeAnyUpgrade(): void
    {
        $response = $this->handle($this->jsonRequest('GET', '/reports/legacy', '2027-03-01', ['meta' => '{']));

        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * Test that a response the router never prepared is downgraded on the way
     * out by every newer change, newest first.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    public function testUnpreparedResponseIsDowngradedOnTheWayOut(): void
    {
        foreach ([RenameUserFullName::class, RenameUserName::class, DecodeMetaString::class] as $class) {
            $this->app?->instance($class, new ScriptedChange(['users.index'], onResponse: static function (VersionedResponse $response) use ($class): void {
                $response->set('trail', [...(array) $response->get('trail', []), $class]);
            }));
        }

        $response = $this->handle($this->request('/users', '2026-06-01'), static function (Request $request): SymfonyResponse {

            $response = new JsonResponse(['data' => []]);

            Downgrader::of($request)?->defer($response, ['data' => []]);

            return $response;
        });

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(['data' => [], 'trail' => [DecodeMetaString::class, RenameUserName::class, RenameUserFullName::class]], $response->getData(true));
        self::assertSame('2026-06-01', $response->headers->get('Api-Version'));
    }

    /**
     * Assert that the request is refused with the given exception, carrying
     * no-store, before it goes on and without a version.
     *
     * @param  class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>  $class
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    private function assertRefusedWith(string $class, Request $request): void
    {
        try {
            $this->handle($request, static fn (): never => self::fail('The request went on.'));
        } catch (ApiException $exception) {
            self::assertInstanceOf($class, $exception);
            self::assertSame(['Cache-Control' => 'no-store'], $exception->getHeaders());
            self::assertFalse($request->attributes->has(ApiVersion::class));

            return;
        }

        self::fail('The request was not refused.');
    }

    /**
     * Pin every caller to the given version, recording each request asked
     * about.
     *
     * @param  string|null  $date
     * @return void
     */
    private function pin(?string $date): void
    {
        $resolve = function (Request $request) use ($date): ?string {
            $this->pinRequests[] = $request;

            return $date;
        };

        $this->app?->instance(ResolvesPinnedApiVersion::class, new readonly class ($resolve) implements ResolvesPinnedApiVersion {
            /**
             * Constructor.
             *
             * @param  \Closure(\Illuminate\Http\Request): (string|null)  $resolve
             */
            public function __construct(

                /** Resolves the pinned version of a request */
                private \Closure $resolve,
            ) {}

            /**
             * Return the pinned version.
             *
             * @param  \Illuminate\Http\Request  $request
             * @return string|null
             */
            #[\Override]
            public function resolve(Request $request): ?string
            {
                return ($this->resolve)($request);
            }
        });
    }

    /**
     * Handle the request through the middleware.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  (\Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response)|null  $next
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\ApiVersionRequiredException
     * @throws \SineMacula\ApiToolkit\Exceptions\UnsupportedApiVersionException
     * @throws \SineMacula\ApiToolkit\Exceptions\RetiredApiVersionException
     */
    private function handle(Request $request, ?\Closure $next = null): SymfonyResponse
    {
        /** @var \SineMacula\ApiToolkit\Http\Middleware\ResolveApiVersion $middleware */
        $middleware = $this->app?->make(ResolveApiVersion::class);

        $this->app?->instance('request', $request);

        return $middleware->handle($request, $next ?? static fn (): SymfonyResponse => new Response('passed'));
    }

    /**
     * Build a GET request, naming the given version in the header.
     *
     * @param  string  $uri
     * @param  string|null  $date
     * @return \Illuminate\Http\Request
     */
    private function request(string $uri, ?string $date = null): Request
    {
        return Request::create($uri, server: $date === null ? [] : ['HTTP_API_VERSION' => $date]);
    }

    /**
     * Build a request carrying the given JSON body, naming the given version in
     * the header.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  string  $date
     * @param  array<string, mixed>  $body
     * @return \Illuminate\Http\Request
     *
     * @throws \JsonException
     */
    private function jsonRequest(string $method, string $uri, string $date, array $body): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_API_VERSION' => $date];

        return Request::create($uri, $method, server: $server, content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * Build a change to every operation that records the given name on the
     * request it upgrades.
     *
     * @param  string  $name
     * @return \SineMacula\ApiToolkit\Versioning\VersionChange
     */
    private function recordingChange(string $name): VersionChange
    {
        return new class ($name) extends VersionChange {
            /**
             * Create a new instance.
             *
             * @param  string  $name
             */
            public function __construct(

                /** The name recorded on each request the change upgrades */
                private readonly string $name,
            ) {}

            /**
             * Describe the change for the clients it breaks.
             *
             * @return string
             */
            #[\Override]
            public function description(): string
            {
                return 'Records the upgrades a request goes through.';
            }

            /**
             * List the operations whose requests the change upgrades.
             *
             * @return list<string>
             */
            #[\Override]
            public function operations(): array
            {
                return [self::EVERY_OPERATION];
            }

            /**
             * Record the change on the request.
             *
             * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedRequest  $request
             * @return void
             */
            #[\Override]
            public function upgradeRequest(VersionedRequest $request): void
            {
                $request->set('upgraded_by', [...(array) $request->get('upgraded_by', []), $this->name]);
            }
        };
    }

    /**
     * Return the application's router.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        /** @var \Illuminate\Routing\Router */
        return $this->app?->make(Router::class);
    }
}
