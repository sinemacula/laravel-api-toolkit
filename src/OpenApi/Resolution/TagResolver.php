<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Routing\Route;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\OpenApi\Attributes\Tag;

/**
 * Resolves the OpenAPI tag an operation is grouped under.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class TagResolver
{
    /** The tag emitted for a route that yields no other name */
    private const string FALLBACK_TAG = 'default';

    /** The tag emitted for a webhook that yields no other name */
    private const string WEBHOOK_TAG = 'Webhooks';

    /**
     * Resolve the tag for the operation: the action's #[Tag], else the
     * controller's, else the tag of the longest configured namespace prefix the
     * controller sits under, else the schema name, else the controller
     * basename. A closure takes its first literal URI segment.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  \Illuminate\Routing\Route  $route
     * @param  string|null  $schemaName
     * @return string
     */
    public function resolve(?string $controllerClass, string $action, Route $route, ?string $schemaName): string
    {
        if ($controllerClass === null) {
            return $this->uriTag($route);
        }

        return $this->explicitTag($controllerClass, $action)
            ?? $this->namespaceTag($controllerClass)
            ?? $schemaName
            ?? $this->controllerTag($controllerClass);
    }

    /**
     * Resolve the tag for a webhook: its class's #[Tag], else the tag of the
     * longest configured namespace prefix the class sits under, else the
     * schema name of its payload, else Webhooks.
     *
     * @param  class-string  $class
     * @param  string|null  $schemaName
     * @return string
     */
    public function resolveWebhook(string $class, ?string $schemaName): string
    {
        return $this->tagFrom(new \ReflectionClass($class))
            ?? $this->namespaceTag($class)
            ?? $schemaName
            ?? self::WEBHOOK_TAG;
    }

    /**
     * Read the #[Tag] declared on the method, else on the controller class.
     *
     * @param  class-string  $controllerClass
     * @param  string  $action
     * @return string|null
     */
    private function explicitTag(string $controllerClass, string $action): ?string
    {
        $method = method_exists($controllerClass, $action)
            ? $this->tagFrom(new \ReflectionMethod($controllerClass, $action))
            : null;

        return $method ?? $this->tagFrom(new \ReflectionClass($controllerClass));
    }

    /**
     * Read the tag name from the first #[Tag] attribute on the reflector.
     *
     * @param  \ReflectionClass<object>|\ReflectionMethod  $reflector
     * @return string|null
     */
    private function tagFrom(\ReflectionClass|\ReflectionMethod $reflector): ?string
    {
        $attributes = $reflector->getAttributes(Tag::class);

        return $attributes === [] ? null : $attributes[0]->newInstance()->name;
    }

    /**
     * Read the tag of the longest configured namespace prefix the class sits
     * under.
     *
     * @param  class-string  $class
     * @return string|null
     */
    private function namespaceTag(string $class): ?string
    {
        $tags = OpenApiSettings::tagNamespaces();

        uksort($tags, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($tags as $prefix => $tag) {
            if (str_starts_with($class, $prefix)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Derive the tag from the controller basename without a "Controller"
     * suffix.
     *
     * @param  class-string  $controllerClass
     * @return string
     */
    private function controllerTag(string $controllerClass): string
    {
        $base = class_basename($controllerClass);

        return (string) preg_replace('/Controller$/', '', $base) ?: $base;
    }

    /**
     * Derive the tag from the first non-parameter URI segment.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return string
     */
    private function uriTag(Route $route): string
    {
        foreach (explode('/', $route->uri()) as $segment) {
            if ($segment !== '' && !str_starts_with($segment, '{')) {
                return $segment;
            }
        }

        return self::FALLBACK_TAG;
    }
}
