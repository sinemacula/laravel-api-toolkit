<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SineMacula\ApiToolkit\Config\VersioningSettings;

/**
 * Tells the routes that negotiate an API version: those in the versioned
 * middleware group, directly or through a group nesting it, that exclude it
 * neither way.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class NegotiatedRoutes
{
    /**
     * Constructor.
     *
     * @param  \Illuminate\Routing\Router  $router
     */
    public function __construct(

        /** The router whose middleware groups are expanded */
        private Router $router,
    ) {}

    /**
     * Determine whether the route negotiates an API version.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return bool
     */
    public function includes(Route $route): bool
    {
        $group = VersioningSettings::group();

        return isset($this->expand($route->middleware())[$group])
            && !isset($this->expand($route->excludedMiddleware())[$group]);
    }

    /**
     * Expand the middleware names through every group they nest.
     *
     * @param  array<array-key, mixed>  $names
     * @return array<string, true>
     */
    private function expand(array $names): array
    {
        $groups   = $this->router->getMiddlewareGroups();
        $expanded = [];

        while ($names !== []) {

            $name = array_shift($names);

            if (!is_string($name) || isset($expanded[$name])) {
                continue;
            }

            $expanded[$name] = true;
            $names           = [...$names, ...$groups[$name] ?? []];
        }

        return $expanded;
    }
}
