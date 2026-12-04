<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceTree;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downgrades the responses and errors of a versioned request through every
 * change newer than its version, newest first, each change finishing before the
 * next-older one starts.
 *
 * A resource response is downgraded once the action has set its final status
 * and headers.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class Downgrader
{
    /** @var \WeakMap<\Illuminate\Http\JsonResponse, array<array-key, mixed>|\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode> The resource responses awaiting their downgrade, with their bodies */
    private \WeakMap $deferred;

    /**
     * Constructor.
     *
     * @param  list<\SineMacula\ApiToolkit\Versioning\VersionChange>  $changes
     * @param  array{string|null, string}  $operation
     */
    public function __construct(

        /** The changes newer than the version, newest first */
        private array $changes,

        /** The route name, if any, and the Controller@action of the operation */
        private array $operation,
    ) {
        $this->deferred = new \WeakMap;
    }

    /**
     * Return the downgrader of the given request, if it negotiated a version.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return self|null
     */
    public static function of(Request $request): ?self
    {
        $downgrader = $request->attributes->get(self::class);

        return $downgrader instanceof self ? $downgrader : null;
    }

    /**
     * Determine whether a newer change reshapes a resource or names the
     * operation.
     *
     * @return bool
     */
    public function reshapesResponses(): bool
    {
        foreach ($this->changes as $change) {
            if ($change->schemas() !== [] || $this->isInScope($change)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hold a resource response and the body it was encoded from, or its root
     * node when the data is not wrapped, until its status and headers are
     * final.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  array<array-key, mixed>|\SineMacula\ApiToolkit\Versioning\Resources\ResourceNode  $body
     * @return void
     */
    public function defer(JsonResponse $response, array|ResourceNode $body): void
    {
        $this->deferred[$response] = $body;
    }

    /**
     * Downgrade a held resource response, once, through each newer change: its
     * resource hook on every node it lists, innermost first, then its response
     * hook.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @return void
     *
     * @throws \LogicException
     */
    public function settle(Request $request, Response $response): void
    {
        if (!$response instanceof JsonResponse || !isset($this->deferred[$response])) {
            return;
        }

        $body      = $this->deferred[$response];
        $root      = $body instanceof ResourceNode ? $body : null;
        $versioned = new VersionedResponse($response, $root === null ? $body : $root->fields());

        unset($this->deferred[$response]);

        foreach ($this->changes as $change) {

            $this->downgradeResources($change, $root ?? $versioned->body());

            if (!$this->isInScope($change)) {
                continue;
            }

            $this->downgradeResponse($change, $versioned, $root);
        }

        $original = $response->original;

        $response->setData(ResourceTree::materialise($root ?? $versioned->body()));
        $response->original = $original;
        $response->prepare($request);
    }

    /**
     * Downgrade an error response rendered from the given envelope through each
     * newer change naming the operation: its error hook, then its response
     * hook, which reads the meta as an array.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  array<array-key, mixed>  $envelope
     * @return void
     */
    public function downgradeError(JsonResponse $response, array $envelope): void
    {
        $versioned = self::hold($response, $envelope);
        $error     = new VersionedError($versioned);

        foreach ($this->changes as $change) {

            if (!$this->isInScope($change)) {
                continue;
            }

            $change->downgradeError($error);
            $change->downgradeResponse($versioned);
        }

        $response->setData(self::castMeta($versioned->body(), static fn (array|object $meta): object => (object) $meta));
    }

    /**
     * Downgrade the error a precognitive validation response is rendered from
     * through each newer change's error hook, returning its field errors.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  array<array-key, mixed>  $envelope
     * @return array<array-key, mixed>
     */
    public function downgradeFieldErrors(JsonResponse $response, array $envelope): array
    {
        $error = new VersionedError(self::hold($response, $envelope));

        foreach ($this->changes as $change) {

            if (!$this->isInScope($change)) {
                continue;
            }

            $change->downgradeError($error);
        }

        return $error->meta();
    }

    /**
     * Hold an error response for its hooks, the meta of its envelope read as an
     * array.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  array<array-key, mixed>  $envelope
     * @return \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse
     */
    private static function hold(JsonResponse $response, array $envelope): VersionedResponse
    {
        return new VersionedResponse($response, self::castMeta($envelope, static fn (array|object $meta): array => (array) $meta));
    }

    /**
     * Return the error envelope with its meta cast by the given callback.
     *
     * @param  array<array-key, mixed>  $envelope
     * @param  \Closure(array<array-key, mixed>|object): (array<array-key, mixed>|object)  $cast
     * @return array<array-key, mixed>
     */
    private static function castMeta(array $envelope, \Closure $cast): array
    {
        $meta = Arr::get($envelope, 'error.meta');

        if (is_array($meta) || is_object($meta)) {
            Arr::set($envelope, 'error.meta', $cast($meta));
        }

        return $envelope;
    }

    /**
     * Run the change's resource hook once on every node of a resource it lists
     * that the body holds when it starts, innermost first.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\VersionChange  $change
     * @param  mixed  $body
     * @return void
     */
    private function downgradeResources(VersionChange $change, mixed $body): void
    {
        $schemas = $change->schemas();
        $visited = [];

        foreach (ResourceTree::nodes($body) as $node) {

            $id = spl_object_id($node);

            if (isset($visited[$id]) || !in_array($node->schema(), $schemas, true)) {
                continue;
            }

            $visited[$id] = true;

            $change->downgradeResource($node);
        }
    }

    /**
     * Run the change's response hook, the body of an unwrapped resource read
     * from and written back to its root node.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\VersionChange  $change
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedResponse  $response
     * @param  \SineMacula\ApiToolkit\Versioning\Resources\ResourceNode|null  $root
     * @return void
     *
     * @throws \LogicException
     */
    private function downgradeResponse(VersionChange $change, VersionedResponse $response, ?ResourceNode $root): void
    {
        if ($root === null) {
            $change->downgradeResponse($response);

            return;
        }

        $response->replaceBody($root->fields());

        $change->downgradeResponse($response);

        /** @var array<string, mixed> $fields */
        $fields = $response->body();

        $root->replace($fields);
    }

    /**
     * Determine whether the change names the operation, or every operation.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\VersionChange  $change
     * @return bool
     */
    private function isInScope(VersionChange $change): bool
    {
        $operations = $change->operations();

        return in_array(VersionChange::EVERY_OPERATION, $operations, true) || array_intersect($this->operation, $operations) !== [];
    }
}
