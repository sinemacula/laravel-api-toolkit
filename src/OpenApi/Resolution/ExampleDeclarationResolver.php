<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use SineMacula\ApiToolkit\OpenApi\Attributes\ErrorExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\PathParameterExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;

/**
 * Resolves the request, response, error and path parameter examples an action
 * declares, and the request examples a webhook's class declares, each kind in
 * declaration order.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ExampleDeclarationResolver
{
    /** The message for an example declared twice */
    private const string DUPLICATE_MESSAGE = 'The %s example %s is declared more than once on %s.';

    /**
     * Resolve the request examples declared on the action.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return list<\SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function requests(?string $controllerClass, string $action): array
    {
        return $this->unique(
            'request',
            $this->declared($controllerClass, $action, RequestExample::class),
            static fn (RequestExample $example): string => sprintf('[%s]', $example->name),
            $controllerClass . '::' . $action,
        );
    }

    /**
     * Resolve the response examples declared on the action.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return list<\SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function responses(?string $controllerClass, string $action): array
    {
        return $this->unique(
            'response',
            $this->declared($controllerClass, $action, ResponseExample::class),
            static fn (ResponseExample $example): string => sprintf('[%s]', $example->name),
            $controllerClass . '::' . $action,
        );
    }

    /**
     * Resolve the error examples declared on the action.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return list<\SineMacula\ApiToolkit\OpenApi\Attributes\ErrorExample>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function errors(?string $controllerClass, string $action): array
    {
        return $this->unique(
            'error',
            $this->declared($controllerClass, $action, ErrorExample::class),
            static fn (ErrorExample $example): string => sprintf('for status %d and error code %d', $example->status->value, $example->code->getCode()),
            $controllerClass . '::' . $action,
        );
    }

    /**
     * Resolve the request examples declared on the webhook's class.
     *
     * @param  class-string  $class
     * @return list<\SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function webhookRequests(string $class): array
    {
        return $this->unique(
            'request',
            self::instances(new \ReflectionClass($class), RequestExample::class),
            static fn (RequestExample $example): string => sprintf('[%s]', $example->name),
            $class,
        );
    }

    /**
     * Resolve the path parameter examples declared on the action, by name.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<string, float|int|string>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function pathParameters(?string $controllerClass, string $action): array
    {
        $examples = $this->unique(
            'path parameter',
            $this->declared($controllerClass, $action, PathParameterExample::class),
            static fn (PathParameterExample $example): string => sprintf('[%s]', $example->name),
            $controllerClass . '::' . $action,
        );

        return array_column($examples, 'value', 'name');
    }

    /**
     * List the file of every example declared on the action.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return list<string>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function files(?string $controllerClass, string $action): array
    {
        $examples = [
            ...$this->requests($controllerClass, $action),
            ...$this->responses($controllerClass, $action),
            ...$this->errors($controllerClass, $action),
        ];

        return array_map(static fn (ErrorExample|RequestExample|ResponseExample $example): string => $example->file, $examples);
    }

    /**
     * Instantiate the action's directives of the attribute, in declaration
     * order.
     *
     * @template TExample of object
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  class-string<TExample>  $attribute
     * @return list<TExample>
     */
    private function declared(?string $controllerClass, string $action, string $attribute): array
    {
        if ($controllerClass === null || !method_exists($controllerClass, $action)) {
            return [];
        }

        return self::instances(new \ReflectionMethod($controllerClass, $action), $attribute);
    }

    /**
     * Instantiate the reflector's directives of the attribute, in declaration
     * order.
     *
     * @template TExample of object
     *
     * @param  \ReflectionClass<object>|\ReflectionMethod  $reflector
     * @param  class-string<TExample>  $attribute
     * @return list<TExample>
     */
    private static function instances(\ReflectionClass|\ReflectionMethod $reflector, string $attribute): array
    {
        return array_map(
            static fn (\ReflectionAttribute $directive): object => $directive->newInstance(),
            $reflector->getAttributes($attribute),
        );
    }

    /**
     * Assert that no two examples share the identity the callback gives them.
     *
     * @template TExample of object
     *
     * @param  string  $kind
     * @param  list<TExample>  $examples
     * @param  \Closure(TExample): string  $identity
     * @param  string  $owner
     * @return list<TExample>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function unique(string $kind, array $examples, \Closure $identity, string $owner): array
    {
        $seen = [];

        foreach ($examples as $example) {

            $key = $identity($example);

            if (in_array($key, $seen, true)) {
                throw new ExampleDeclarationException(sprintf(self::DUPLICATE_MESSAGE, $kind, $key, $owner));
            }

            $seen[] = $key;
        }

        return $examples;
    }
}
