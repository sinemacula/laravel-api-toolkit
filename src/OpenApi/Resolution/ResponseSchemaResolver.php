<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;

/**
 * Resolves the declared success body of an action.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ResponseSchemaResolver
{
    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver  $classes
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder  $envelope
     */
    public function __construct(

        /** The resolver of the schema the declared classes describe. */
        private ClassSchemaResolver $classes,

        /** The builder assembling the shared response envelopes. */
        private EnvelopeBuilder $envelope,
    ) {}

    /**
     * Determine whether the action carries a #[ResponseSchema] directive.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return bool
     */
    public function declares(?string $controllerClass, string $action): bool
    {
        return $this->directive($controllerClass, $action) !== null;
    }

    /**
     * Determine whether the action's #[ResponseSchema] directive names the
     * given resource and no other class, in the given shape, read through the
     * query.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  class-string  $resourceClass
     * @param  bool  $collection
     * @return bool
     */
    public function declaresResource(?string $controllerClass, string $action, string $resourceClass, bool $collection): bool
    {
        $directive = $this->directive($controllerClass, $action);

        return $directive !== null
            && $directive->collection === $collection
            && $directive->queryable
            && array_unique($directive->schemas) === [$resourceClass];
    }

    /**
     * Determine whether the action's #[ResponseSchema] directive declares a
     * collection.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return bool
     */
    public function declaresCollection(?string $controllerClass, string $action): bool
    {
        return $this->directive($controllerClass, $action)?->collection === true;
    }

    /**
     * Determine whether the action's #[ResponseSchema] body is documented and
     * names a DefinesSchema shape, which takes declared examples.
     *
     * A class that is also a registered resource is documented as the resource.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return bool
     */
    public function declaresShape(?string $controllerClass, string $action): bool
    {
        return $this->classes->describesShape($this->directive($controllerClass, $action)->schemas ?? []);
    }

    /**
     * Resolve the success-body schema declared by the action.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<string, mixed>|null
     */
    public function resolve(?string $controllerClass, string $action): ?array
    {
        $directive = $this->directive($controllerClass, $action);

        if ($directive === null) {
            return null;
        }

        $data = $this->classes->schemaFor($directive->schemas);

        if ($data === null) {
            return null;
        }

        return $directive->collection
            ? $this->envelope->anyCollectionEnvelopeFor($data)
            : $this->envelope->singleEnvelopeFor($data);
    }

    /**
     * Read the #[ResponseSchema] directive declared on the action, if any.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return \SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema|null
     */
    private function directive(?string $controllerClass, string $action): ?ResponseSchema
    {
        if ($controllerClass === null || !method_exists($controllerClass, $action)) {
            return null;
        }

        $attributes = (new \ReflectionMethod($controllerClass, $action))->getAttributes(ResponseSchema::class);

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }
}
