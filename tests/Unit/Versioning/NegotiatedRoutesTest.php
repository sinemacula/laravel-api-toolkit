<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Versioning\NegotiatedRoutes;
use Tests\TestCase;

/**
 * Tests for the routes that negotiate an API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(NegotiatedRoutes::class)]
final class NegotiatedRoutesTest extends TestCase
{
    /**
     * Provide routes by their middleware and the middleware they exclude, with
     * whether they negotiate a version.
     *
     * @return iterable<string, array{list<string>, list<string>, bool}>
     */
    public static function routeProvider(): iterable
    {
        yield 'in the group' => [['api'], [], true];
        yield 'in a group nesting it' => [['partner'], [], true];
        yield 'in a group nesting it twice over' => [['admin'], [], true];
        yield 'beside other middleware' => [['web', 'api'], [], true];
        yield 'outside the group' => [['web'], [], false];
        yield 'in no group' => [[], [], false];
        yield 'in groups nesting each other' => [['cycle'], [], false];
        yield 'in a group listing a member twice' => [['repeat'], [], true];
        yield 'excluding the group' => [['api'], ['api'], false];
        yield 'excluding a group nesting it' => [['partner'], ['partner'], false];
        yield 'excluding another group' => [['api', 'partner'], ['web'], true];
    }

    /**
     * Test that a route negotiates a version when it sits in the configured
     * group, directly or through nested groups, and excludes it neither way.
     *
     * @param  list<string>  $middleware
     * @param  list<string>  $excluded
     * @param  bool  $negotiates
     * @return void
     */
    #[DataProvider('routeProvider')]
    public function testRouteNegotiatesWithinTheGroup(array $middleware, array $excluded, bool $negotiates): void
    {
        self::assertSame($negotiates, $this->negotiatedRoutes()->includes($this->route($middleware, $excluded)));
    }

    /**
     * Test that the configured group is the one negotiated.
     *
     * @return void
     */
    public function testConfiguredGroupIsNegotiated(): void
    {
        Config::set('api-toolkit.versioning.group', 'partner');

        self::assertTrue($this->negotiatedRoutes()->includes($this->route(['partner'], [])));
        self::assertFalse($this->negotiatedRoutes()->includes($this->route(['api'], [])));
    }

    /**
     * Build the routes negotiating a version over a router whose groups nest.
     *
     * @return \SineMacula\ApiToolkit\Versioning\NegotiatedRoutes
     */
    private function negotiatedRoutes(): NegotiatedRoutes
    {
        $router = $this->app?->make(Router::class);

        assert($router instanceof Router);

        $router->middlewareGroup('partner', ['api']);
        $router->middlewareGroup('admin', ['web', 'partner']);
        $router->middlewareGroup('cycle', ['loop']);
        $router->middlewareGroup('loop', ['cycle']);
        $router->middlewareGroup('repeat', ['web', 'web', 'api']);

        return new NegotiatedRoutes($router);
    }

    /**
     * Build a route running and excluding the given middleware.
     *
     * @param  list<string>  $middleware
     * @param  list<string>  $excluded
     * @return \Illuminate\Routing\Route
     */
    private function route(array $middleware, array $excluded): Route
    {
        return (new Route(['GET'], '/users', static fn (): string => 'users'))->middleware($middleware)->withoutMiddleware($excluded);
    }
}
