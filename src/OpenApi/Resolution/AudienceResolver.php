<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Routing\Route;
use SineMacula\ApiToolkit\Enums\AudiencePosture;
use SineMacula\ApiToolkit\OpenApi\Attributes\DocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\NotDocumentedIn;
use SineMacula\ApiToolkit\OpenApi\Attributes\Undocumented;

/**
 * Decides whether a route belongs to a given OpenAPI audience.
 *
 * The most specific level that names the audience wins: route macro, then
 * method, then class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class AudienceResolver
{
    /** @var string The route action key the route macros store directives on. */
    public const string ROUTE_ACTION_KEY = 'sinemacula.openapi.audience';

    /**
     * Determine whether the route belongs to the given audience.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\Enums\AudiencePosture  $posture
     * @param  class-string|null  $controllerClass
     * @param  string|null  $method
     * @param  \Illuminate\Routing\Route  $route
     * @return bool
     */
    public function isInAudience(string $audience, AudiencePosture $posture, ?string $controllerClass, ?string $method, Route $route): bool
    {
        return $this->isInAudienceByLevels($audience, $posture, [
            $this->routeDirectives($route),
            $this->methodDirectives($controllerClass, $method),
            $this->classDirectives($controllerClass),
        ]);
    }

    /**
     * Determine whether a class, such as one declaring a webhook, belongs to
     * the given audience by its class-level directives.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\Enums\AudiencePosture  $posture
     * @param  class-string  $class
     * @return bool
     */
    public function isClassInAudience(string $audience, AudiencePosture $posture, string $class): bool
    {
        return $this->isInAudienceByLevels($audience, $posture, [$this->classDirectives($class)]);
    }

    /**
     * Determine membership by the first level naming the audience, else by the
     * posture.
     *
     * @param  string  $audience
     * @param  \SineMacula\ApiToolkit\Enums\AudiencePosture  $posture
     * @param  list<array{undocumented: bool, documentedIn: list<string>, notDocumentedIn: list<string>}|null>  $levels
     * @return bool
     */
    private function isInAudienceByLevels(string $audience, AudiencePosture $posture, array $levels): bool
    {
        foreach ($levels as $level) {

            if ($level === null) {
                continue;
            }

            $included = in_array($audience, $level['documentedIn'], true);
            $excluded = in_array($audience, $level['notDocumentedIn'], true);

            if (!$included && !$excluded && !$level['undocumented']) {
                continue;
            }

            return $included && !$excluded;
        }

        return $posture === AudiencePosture::BLOCKLIST;
    }

    /**
     * Read the directives stored on the route by the route macros.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return array{undocumented: bool, documentedIn: list<string>, notDocumentedIn: list<string>}|null
     */
    private function routeDirectives(Route $route): ?array
    {
        $stored = $route->getAction(self::ROUTE_ACTION_KEY);

        if (!is_array($stored)) {
            return null;
        }

        return [
            'undocumented'    => (bool) ($stored['undocumented'] ?? false),
            'documentedIn'    => array_values(array_filter((array) ($stored['documentedIn'] ?? []), is_string(...))),
            'notDocumentedIn' => array_values(array_filter((array) ($stored['notDocumentedIn'] ?? []), is_string(...))),
        ];
    }

    /**
     * Read the directives declared by attributes on the action method.
     *
     * @param  class-string|null  $controllerClass
     * @param  string|null  $method
     * @return array{undocumented: bool, documentedIn: list<string>, notDocumentedIn: list<string>}|null
     */
    private function methodDirectives(?string $controllerClass, ?string $method): ?array
    {
        if ($controllerClass === null || $method === null) {
            return null;
        }

        if (!class_exists($controllerClass) || !method_exists($controllerClass, $method)) {
            return null;
        }

        return $this->directivesFrom(new \ReflectionMethod($controllerClass, $method));
    }

    /**
     * Read the directives declared by attributes on the controller class.
     *
     * @param  class-string|null  $controllerClass
     * @return array{undocumented: bool, documentedIn: list<string>, notDocumentedIn: list<string>}|null
     */
    private function classDirectives(?string $controllerClass): ?array
    {
        if ($controllerClass === null || !class_exists($controllerClass)) {
            return null;
        }

        return $this->directivesFrom(new \ReflectionClass($controllerClass));
    }

    /**
     * Collapse the audience attributes on a reflector into a directive set.
     *
     * @param  \ReflectionClass<object>|\ReflectionMethod  $reflector
     * @return array{undocumented: bool, documentedIn: list<string>, notDocumentedIn: list<string>}|null
     */
    private function directivesFrom(\ReflectionClass|\ReflectionMethod $reflector): ?array
    {
        $undocumented    = $reflector->getAttributes(Undocumented::class) !== [];
        $documentedIn    = [];
        $notDocumentedIn = [];

        foreach ($reflector->getAttributes(DocumentedIn::class) as $attribute) {
            $documentedIn = array_merge($documentedIn, $attribute->newInstance()->audiences);
        }

        foreach ($reflector->getAttributes(NotDocumentedIn::class) as $attribute) {
            $notDocumentedIn = array_merge($notDocumentedIn, $attribute->newInstance()->audiences);
        }

        if (!$undocumented && $documentedIn === [] && $notDocumentedIn === []) {
            return null;
        }

        return [
            'undocumented'    => $undocumented,
            'documentedIn'    => $documentedIn,
            'notDocumentedIn' => $notDocumentedIn,
        ];
    }
}
