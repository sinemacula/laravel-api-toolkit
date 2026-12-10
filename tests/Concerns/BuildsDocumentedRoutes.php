<?php

declare(strict_types = 1);

namespace Tests\Concerns;

use Illuminate\Routing\Route;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\RoutePathFormResolver;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\Resources\UserResource;

/**
 * Builds documented routes over a plain controller action, and documented
 * webhooks, outside any router.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
trait BuildsDocumentedRoutes
{
    /**
     * Build a documented route for the path and verbs.
     *
     * @param  string  $path
     * @param  non-empty-list<string>  $verbs
     * @param  array<string, string>  $operationIds
     * @param  string  $tag
     * @param  string|null  $summary
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private static function documentedRoute(string $path, array $verbs = ['get'], array $operationIds = [], string $tag = 'Widget', ?string $summary = null): DocumentedRoute
    {
        return self::documentedForms($path, $verbs, [$operationIds], $tag, $summary)[0];
    }

    /**
     * Build a documented route for each path form of the URI, shortest first,
     * each form taking its own operationIds.
     *
     * @param  string  $uri
     * @param  non-empty-list<string>  $verbs
     * @param  non-empty-list<array<string, string>>  $operationIds
     * @param  string  $tag
     * @param  string|null  $summary
     * @return non-empty-list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>
     */
    private static function documentedForms(string $uri, array $verbs = ['get'], array $operationIds = [[]], string $tag = 'Widget', ?string $summary = null): array
    {
        $route = new Route(array_map(strtoupper(...), $verbs), ltrim($uri, '/'), [PathPlainController::class, 'report']);
        $forms = (new RoutePathFormResolver)->resolve($route);
        $built = [];

        foreach ($forms as $index => $form) {
            $built[] = new DocumentedRoute(
                $route,
                PathPlainController::class,
                'report',
                $form,
                $verbs,
                null,
                $tag,
                $operationIds[$index] ?? [],
                $summary,
                false,
                $forms[0]->path,
                $operationIds[0][$verbs[0]] ?? null,
            );
        }

        return $built;
    }

    /**
     * Build a documented webhook carrying a user resource.
     *
     * @param  string  $name
     * @param  string  $tag
     * @param  string|null  $operationId
     * @param  class-string  $class
     * @param  string|null  $since
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook
     */
    private static function documentedWebhook(
        string $name,
        string $tag = 'Webhooks',
        ?string $operationId = null,
        string $class = UserUpdatedWebhook::class,
        ?string $since = null,
    ): DocumentedWebhook {
        return new DocumentedWebhook($class, new Webhook($name, UserResource::class, since: $since), $tag, $operationId);
    }

    /**
     * Build routes, one per tag, for each audience.
     *
     * @param  array<string, list<string>>  $tagsByAudience
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes
     */
    private static function taggedRoutes(array $tagsByAudience): DocumentedRoutes
    {
        $byAudience = [];

        foreach ($tagsByAudience as $audience => $tags) {
            $byAudience[$audience] = array_map(static fn (string $tag) => self::documentedRoute('/' . $audience . '/' . $tag, tag: $tag), $tags);
        }

        return new DocumentedRoutes($byAudience, false);
    }
}
