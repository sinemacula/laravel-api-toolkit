<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseHeaderCollisionException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseStatusResolver;

/**
 * Applies what an action declares about its success response.
 *
 * A no-content status drops the body and the headers of the default response,
 * and a declared description replaces the generated one.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SuccessResponseBuilder
{
    /** The media type every documented response body is served under */
    public const string MEDIA_TYPE = 'application/json';

    /** The message thrown when an action redeclares an exporter-emitted header */
    private const string HEADER_COLLISION_MESSAGE = 'The %s header declared for %s::%s is emitted by the exporter and cannot be redeclared';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder  $envelope
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver  $responseSchema
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver  $responseHeaders
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ResponseStatusResolver  $responseStatus
     */
    public function __construct(

        /** The builder assembling the shared response envelopes. */
        private EnvelopeBuilder $envelope,

        /** The resolver of an action's declared response body. */
        private ResponseSchemaResolver $responseSchema,

        /** The resolver of the headers an action declares it responds with. */
        private ResponseHeaderResolver $responseHeaders,

        /** The resolver of the success status an action declares. */
        private ResponseStatusResolver $responseStatus,
    ) {}

    /**
     * Apply the action's declared status and headers to its default success
     * response, adding the headers the route emits whatever the status and
     * those only a response with a body carries.
     *
     * @param  array<int|string, array<string, mixed>>  $responses
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  array<string, array<string, mixed>>  $emitted
     * @param  array<string, array<string, mixed>>  $bodyHeaders
     * @return array<int|string, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseHeaderCollisionException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseStatusConflictException
     */
    public function declare(array $responses, ?string $controllerClass, string $action, array $emitted = [], array $bodyHeaders = []): array
    {
        $declared = $this->responseHeaders->forAction($controllerClass, $action);

        return array_map(
            function (array $response) use ($controllerClass, $action, $emitted, $bodyHeaders, $declared): array {
                $added    = isset($response['content']) ? [...$bodyHeaders, ...$emitted] : $emitted;
                $response = $this->withHeaders($response, $added, $controllerClass, $action);

                return $this->withHeaders($response, $declared, $controllerClass, $action);
            },
            $this->withStatus($responses, $controllerClass, $action),
        );
    }

    /**
     * Determine whether a #[ResponseSchema] replaces the given resource's body.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @param  class-string  $resourceClass
     * @param  bool  $collection
     * @return bool
     */
    public function replacesResource(?string $controllerClass, string $action, string $resourceClass, bool $collection): bool
    {
        return $this->responseSchema->declares($controllerClass, $action)
            && !$this->responseSchema->declaresResource($controllerClass, $action, $resourceClass, $collection);
    }

    /**
     * Determine whether the action declares a status answered with no body.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return bool
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseStatusConflictException
     */
    public function hasNoContent(?string $controllerClass, string $action): bool
    {
        return $this->responseStatus->resolve($controllerClass, $action)?->hasNoContent() === true;
    }

    /**
     * Build the success body of an action outside the resource contract, with
     * the total-count header of a declared collection.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array{headers?: array<string, array{'$ref': string}>, content: array<string, array{schema: array<string, mixed>}>}
     */
    public function body(?string $controllerClass, string $action): array
    {
        $schema = $this->responseSchema->resolve($controllerClass, $action) ?? $this->envelope->undocumentedEnvelope();
        $body   = ['content' => [self::MEDIA_TYPE => ['schema' => $schema]]];

        return $this->responseSchema->declaresCollection($controllerClass, $action)
            ? ['headers' => $this->envelope->collectionHeaders(), ...$body]
            : $body;
    }

    /**
     * Move the success response under the status the action declares, with the
     * description it declares.
     *
     * @param  array<int|string, array<string, mixed>>  $responses
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<int|string, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseStatusConflictException
     */
    private function withStatus(array $responses, ?string $controllerClass, string $action): array
    {
        $directive = $this->responseStatus->resolve($controllerClass, $action);
        $default   = array_key_first($responses);

        if ($directive === null) {
            return $responses;
        }

        if ($directive->status->value === $default) {
            return [$default => ['description' => $directive->description ?? $responses[$default]['description']] + $responses[$default]];
        }

        $response = ['description' => $directive->description ?? $directive->status->getReasonPhrase() . '.'];

        return [$directive->status->value => $directive->hasNoContent() ? $response : $response + $responses[$default] + $this->body($controllerClass, $action)];
    }

    /**
     * Attach the declared headers after any the exporter emits itself.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, array<string, mixed>>  $declared
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseHeaderCollisionException
     */
    private function withHeaders(array $response, array $declared, ?string $controllerClass, string $action): array
    {
        if ($declared === []) {
            return $response;
        }

        /** @var array<string, array<string, mixed>> $emitted */
        $emitted = $response['headers'] ?? [];
        $owned   = array_change_key_case($emitted);

        foreach (array_keys($declared) as $name) {
            if (array_key_exists(strtolower($name), $owned)) {
                throw new ResponseHeaderCollisionException(sprintf(self::HEADER_COLLISION_MESSAGE, $name, $controllerClass, $action));
            }
        }

        return ['description' => $response['description'], 'headers' => [...$emitted, ...$declared]] + $response;
    }
}
