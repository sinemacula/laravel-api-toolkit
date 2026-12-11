<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\Http\Middleware\RequireJsonBody;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;

/**
 * Attaches the examples an action declares to its operation: request examples
 * to its request body, response examples to its success body, each error
 * example in place of its code's shared one, and each path parameter example to
 * its parameter.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DeclaredExampleBuilder
{
    /** The media type every documented response body is served under */
    private const string MEDIA_TYPE = SuccessResponseBuilder::MEDIA_TYPE;

    /** The message for a request example on a route that sends no body */
    private const string BODYLESS_ROUTE_MESSAGE = 'The request example [%s] on %s::%s cannot be declared: no verb of its route sends a body.';

    /** The message for a request example on an operation documenting no body */
    private const string BODYLESS_REQUEST_MESSAGE = 'The request example [%s] on %s::%s cannot be declared: its %s operation documents no request body.';

    /** The message for an example declared on a body that is not a shape */
    private const string UNSHAPED_EXAMPLE_MESSAGE = 'The response example [%s] on %s::%s cannot be declared: the response body is not a DefinesSchema shape.'
        . ' A resource body\'s examples are generated, so give its fields example values instead.';

    /** The message for an example naming a status the action does not answer with */
    private const string EXAMPLE_STATUS_MESSAGE = 'The response example [%s] on %s::%s names status %d, but the action answers with %d.';

    /** The message for an example naming a status that has no body */
    private const string BODYLESS_EXAMPLE_MESSAGE = 'The response example [%s] on %s::%s names status %d, which has no body.';

    /** The message for an error example the operation does not answer with */
    private const string UNANSWERED_ERROR_MESSAGE = 'The error example [%s] on %s::%s names status %d with error code %d, which the operation does not answer with.';

    /** The message for an error example file rendering another error */
    private const string MISMATCHED_ERROR_MESSAGE = 'The error example [%s] on %s::%s must carry status %d and error code %d, as declared.';

    /** The message for a path parameter example naming no parameter of the route's path */
    private const string UNKNOWN_PARAMETER_MESSAGE = 'The path parameter example [%s] on %s::%s cannot be declared: its route has no such path parameter.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver  $responseSchema
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver  $declarations
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory  $files
     */
    public function __construct(

        /** The resolver of an action's declared response body. */
        private ResponseSchemaResolver $responseSchema,

        /** The resolver of the examples an action declares. */
        private ExampleDeclarationResolver $declarations = new ExampleDeclarationResolver,

        /** The directory the declared example files are read from. */
        private ExampleDirectory $files = new ExampleDirectory,
    ) {}

    /**
     * Attach the examples the route's action declares to its operation under
     * the verb, read for the audience.
     *
     * @param  array<string, mixed>  $operation
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  string  $verb
     * @param  string  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    public function withExamples(array $operation, DocumentedRoute $route, string $verb, string $audience): array
    {
        $operation = $this->withRequestExamples($operation, $route, $verb, $audience);
        $operation = $this->withResponseExamples($operation, $route->controllerClass, $route->action, $audience);
        $operation = $this->withErrorExamples($operation, $route->controllerClass, $route->action, $audience);

        return $this->withPathParameterExamples($operation, $route);
    }

    /**
     * Attach the declared request examples to the operation's request body; a
     * verb sending no body may document none where another of its route's verbs
     * sends one.
     *
     * @param  array<string, mixed>  $operation
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @param  string  $verb
     * @param  string  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withRequestExamples(array $operation, DocumentedRoute $route, string $verb, string $audience): array
    {
        $examples = $this->declarations->requests($route->controllerClass, $route->action);

        if ($examples === []) {
            return $operation;
        }

        $sends = static fn (string $method): bool => in_array(strtoupper($method), RequireJsonBody::METHODS, true);

        if (array_filter($route->verbs, $sends) === []) {
            throw new ExampleDeclarationException(sprintf(self::BODYLESS_ROUTE_MESSAGE, $examples[0]->name, $route->controllerClass, $route->action));
        }

        /** @var array<string, mixed>|null $content */
        $content = $operation['requestBody']['content'] ?? null;

        if ($content === null && $sends($verb)) {
            throw new ExampleDeclarationException(sprintf(self::BODYLESS_REQUEST_MESSAGE, $examples[0]->name, $route->controllerClass, $route->action, strtoupper($verb)));
        }

        if ($content === null) {
            return $operation;
        }

        $media = array_key_first($content);

        foreach ($examples as $example) {
            $operation['requestBody']['content'][$media]['examples'][$example->name] = $this->files->read($example->file, $audience)->toArray();
        }

        return $operation;
    }

    /**
     * Attach the declared response examples to the success body.
     *
     * @param  array<string, mixed>  $operation
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  string  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withResponseExamples(array $operation, ?string $controllerClass, string $action, string $audience): array
    {
        $examples = $this->declarations->responses($controllerClass, $action);

        if ($examples === []) {
            return $operation;
        }

        if (!$this->responseSchema->declaresShape($controllerClass, $action)) {
            throw new ExampleDeclarationException(sprintf(self::UNSHAPED_EXAMPLE_MESSAGE, $examples[0]->name, $controllerClass, $action));
        }

        /** @var array<int, array<string, mixed>> $responses */
        $responses = $operation['responses'];

        foreach ($examples as $example) {
            $responses = $this->withResponseExample($responses, $example, $controllerClass, $action, $audience);
        }

        $operation['responses'] = $responses;

        return $operation;
    }

    /**
     * Attach a declared example to the body of the success response, the first
     * of the responses.
     *
     * @param  array<int, array<string, mixed>>  $responses
     * @param  \SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample  $example
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  string  $audience
     * @return array<int, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withResponseExample(array $responses, ResponseExample $example, ?string $controllerClass, string $action, string $audience): array
    {
        $status = array_key_first($responses);

        if ($example->status->value !== $status) {
            throw new ExampleDeclarationException(sprintf(self::EXAMPLE_STATUS_MESSAGE, $example->name, $controllerClass, $action, $example->status->value, $status));
        }

        if (!isset($responses[$status]['content'][self::MEDIA_TYPE]['schema'])) {
            throw new ExampleDeclarationException(sprintf(self::BODYLESS_EXAMPLE_MESSAGE, $example->name, $controllerClass, $action, $status));
        }

        $responses[$status]['content'][self::MEDIA_TYPE]['examples'][$example->name] = $this->files->read($example->file, $audience)->toArray();

        return $responses;
    }

    /**
     * Replace each code's shared example on an error response by the examples
     * declared for it, under their names and in declaration order.
     *
     * @param  array<string, mixed>  $operation
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  string  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withErrorExamples(array $operation, ?string $controllerClass, string $action, string $audience): array
    {
        foreach ($this->errorExamples($operation, $controllerClass, $action, $audience) as $status => $declared) {

            /** @var array<string, mixed> $examples */
            $examples = $operation['responses'][$status]['content'][self::MEDIA_TYPE]['examples'];
            $replaced = [];

            foreach ($examples as $name => $example) {
                $replaced += $declared[$name] ?? [$name => $example];
            }

            $operation['responses'][$status]['content'][self::MEDIA_TYPE]['examples'] = $replaced;
        }

        return $operation;
    }

    /**
     * Read the declared error examples, by status, then by the name of the
     * shared example of their code, then by their own name.
     *
     * @param  array<string, mixed>  $operation
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  string  $audience
     * @return array<int, array<string, array<string, array<string, mixed>>>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function errorExamples(array $operation, ?string $controllerClass, string $action, string $audience): array
    {
        $examples = [];

        foreach ($this->declarations->errors($controllerClass, $action) as $example) {

            $status = $example->status->value;
            $code   = $example->code->getCode();
            $shared = sprintf(ErrorExampleBuilder::NAME_FORMAT, $code);

            if (!isset($operation['responses'][$status]['content'][self::MEDIA_TYPE]['examples'][$shared])) {
                throw new ExampleDeclarationException(sprintf(self::UNANSWERED_ERROR_MESSAGE, $example->name, $controllerClass, $action, $status, $code));
            }

            $declared = $this->files->read($example->file, $audience);
            $error    = (array) (((array) $declared->value)['error'] ?? []);

            if ([$error['status'] ?? null, $error['code'] ?? null] !== [$status, $code]) {
                throw new ExampleDeclarationException(sprintf(self::MISMATCHED_ERROR_MESSAGE, $example->name, $controllerClass, $action, $status, $code));
            }

            $examples[$status][$shared][$example->name] = $declared->toArray();
        }

        return $examples;
    }

    /**
     * Attach the declared path parameter examples to the operation's path
     * parameters; a form omitting an optional parameter has none to carry it.
     *
     * @param  array<string, mixed>  $operation
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     */
    private function withPathParameterExamples(array $operation, DocumentedRoute $route): array
    {
        $examples = $this->declarations->pathParameters($route->controllerClass, $route->action);
        $names    = $route->route->toSymfonyRoute()->compile()->getPathVariables();
        $unknown  = array_values(array_diff(array_keys($examples), $names));

        if ($unknown !== []) {
            throw new ExampleDeclarationException(sprintf(self::UNKNOWN_PARAMETER_MESSAGE, $unknown[0], $route->controllerClass, $route->action));
        }

        /** @var array<int, array{in?: string, name?: string}> $parameters */
        $parameters = $operation['parameters'] ?? [];

        foreach ($parameters as $index => $parameter) {

            $name = $parameter['name'] ?? '';

            if (($parameter['in'] ?? null) !== 'path' || !array_key_exists($name, $examples)) {
                continue;
            }

            $operation['parameters'][$index]['example'] = $examples[$name];
        }

        return $operation;
    }
}
