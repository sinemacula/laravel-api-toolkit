<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Naming;

use SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;

/**
 * Guards the exported operations and webhooks against two of them sharing an
 * operationId.
 *
 * Ids must be unique across every audience, since the operation descriptions
 * keyed by them are shared.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class OperationIdCollisionGuard
{
    /** The message describing an operationId collision */
    private const string COLLISION_MESSAGE = 'The operationId "%s" is claimed by both [%s] and [%s]. Ids must be unique across every audience: %s.';

    /** The remedy for a collision between derived ids */
    private const string DERIVED_REMEDY = 'name the routes apart, or declare distinct #[Operation] ids on separate controller actions';

    /** The remedy for a collision involving a declared id */
    private const string DECLARED_REMEDY = 'a declared #[Operation] id overrides the route name,'
        . ' so drop it and name the routes apart, or declare distinct ids on separate controller actions';

    /** The remedy for a collision involving a webhook */
    private const string WEBHOOK_REMEDY = 'a webhook takes its #[Webhook] id, else its name, so declare a distinct id on the webhook';

    /**
     * Assert that no two operations or webhooks claim one id.
     *
     * Each exported verb claims its own id and its route's primary id, which
     * its description falls back to, as the primary operation's claim. An
     * operation is its verb, path and handler: a controller action is one
     * handler however many routes and audiences export it, and a closure is a
     * handler of its route alone. A webhook is one operation in every audience
     * documenting it.
     *
     * @param  array<string, array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>>  $operations
     * @param  array<array-key, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>  $webhooks
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     */
    public function assertUnique(array $operations, array $webhooks = []): void
    {
        $claims = [];

        foreach ([...$this->claimsOf($operations), ...$this->webhookClaimsOf($webhooks)] as [$id, $operation, $claim]) {

            if ($id === null) {
                continue;
            }

            $claims[$id][$operation] ??= $claim;

            if (count($claims[$id]) > 1) {
                throw $this->collision($id, ...array_values($claims[$id]));
            }
        }
    }

    /**
     * Describe the collision of the two claims, each a label and the remedy its
     * cause calls for, with a webhook's remedy before a declared id's.
     *
     * @param  string  $id
     * @param  array{string, string}  $first
     * @param  array{string, string}  $second
     * @return \SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException
     */
    private function collision(string $id, array $first, array $second): OperationIdCollisionException
    {
        $remedies = [$first[1], $second[1]];

        $remedy = match (true) {
            in_array(self::WEBHOOK_REMEDY, $remedies, true)  => self::WEBHOOK_REMEDY,
            in_array(self::DECLARED_REMEDY, $remedies, true) => self::DECLARED_REMEDY,
            default                                          => self::DERIVED_REMEDY,
        };

        return new OperationIdCollisionException(sprintf(self::COLLISION_MESSAGE, $id, $first[0], $second[0], $remedy));
    }

    /**
     * Identify the operation the route exports under the verb and path.
     *
     * @param  string  $verb
     * @param  string  $path
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute  $route
     * @return string
     */
    private function operationOf(string $verb, string $path, DocumentedRoute $route): string
    {
        $handler = $route->controllerClass === null
            ? [spl_object_id($route->route)]
            : [$route->controllerClass, $route->action];

        return implode(' ', [$verb, $path, ...$handler]);
    }

    /**
     * Yield each id an operation claims, the operation claiming it, and the
     * claim's label and remedy: the operation's own id, then its route's
     * primary id, claimed by the route's primary operation.
     *
     * @param  array<string, array<string, array<string, \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute>>>  $operations
     * @return list<array{string|null, string, array{string, string}}>
     */
    private function claimsOf(array $operations): array
    {
        $claims = [];

        foreach ($operations as $paths) {
            foreach ($paths as $verbs) {
                foreach ($verbs as $verb => $route) {

                    $claim = [$route->label($verb), $route->operationIdDeclared ? self::DECLARED_REMEDY : self::DERIVED_REMEDY];

                    $claims[] = [$route->operationIds[$verb] ?? null, $this->operationOf($verb, $route->form->path, $route), $claim];
                    $claims[] = [$route->primaryOperationId, $this->operationOf($route->verbs[0], $route->primaryPath, $route), $claim];
                }
            }
        }

        return $claims;
    }

    /**
     * List the id each webhook claims, the webhook claiming it, and the claim's
     * label and remedy.
     *
     * @param  array<array-key, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>  $webhooks
     * @return list<array{string|null, string, array{string, string}}>
     */
    private function webhookClaimsOf(array $webhooks): array
    {
        return array_map(
            static fn (DocumentedWebhook $webhook): array => [$webhook->operationId, 'webhook ' . $webhook->webhook->name, [$webhook->label(), self::WEBHOOK_REMEDY]],
            array_merge(...array_values($webhooks)),
        );
    }
}
