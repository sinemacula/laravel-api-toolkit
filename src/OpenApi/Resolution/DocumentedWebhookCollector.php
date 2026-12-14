<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Config\OpenApiWebhookSettings;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;

/**
 * Collects the configured webhooks each exported audience documents.
 *
 * A webhook's name is how a version change names it, so it must name no other
 * webhook and no route.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class DocumentedWebhookCollector
{
    /** The message for a listed class that does not exist */
    private const string MISSING_MESSAGE = 'The webhook class [%s] listed in api-toolkit.openapi.webhooks.classes does not exist.';

    /** The message for a listed class declaring no webhook */
    private const string UNDECLARED_MESSAGE = 'The class [%s] listed in api-toolkit.openapi.webhooks.classes declares no #[Webhook].';

    /** The message for two webhooks sharing a name */
    private const string SHARED_NAME_MESSAGE = 'The webhook name [%s] is declared by both [%s] and [%s].';

    /** The message for a webhook named as a route */
    private const string ROUTE_NAME_MESSAGE = 'The webhook name [%s] on [%s] is also a route name, so a version change naming it would reach both.';

    /** The message for a webhook sent since an unpublished version */
    private const string SINCE_MESSAGE = 'The webhook [%s] on [%s] is sent since [%s], which is not a published API version.';

    /** The message for a webhook describing a payload property no envelope declares */
    private const string ENVELOPELESS_MESSAGE = 'The webhook [%s] on [%s] declares dataDescription, but api-toolkit.openapi.webhooks.envelope configures no envelope.';

    /**
     * Constructor.
     *
     * @param  \Illuminate\Routing\Router  $router
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceResolver  $audience
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver  $tags
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver  $classes
     */
    public function __construct(

        /** The router whose route names a webhook name must not take. */
        private Router $router,

        /** The resolver deciding audience membership per class. */
        private AudienceResolver $audience,

        /** The registry supplying each audience's posture. */
        private AudienceConfiguration $audiences,

        /** The resolver naming the tag each webhook is grouped under. */
        private TagResolver $tags,

        /** The resolver telling a registered resource payload apart. */
        private ClassSchemaResolver $classes,
    ) {}

    /**
     * Collect the webhooks each of the given audiences documents, in the
     * configured order.
     *
     * @param  list<string>  $audiences
     * @return array<string, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    public function collect(array $audiences): array
    {
        $idsEnabled = OpenApiSettings::shouldExportOperationIds();
        $routeNames = array_flip(array_filter(array_map(static fn (Route $route): ?string => $route->getName(), $this->router->getRoutes()->getRoutes()), is_string(...)));
        $byAudience = array_fill_keys($audiences, []);
        $owners     = [];

        foreach (OpenApiWebhookSettings::classes() as $class) {

            $webhook = $this->declaration($class);

            $this->assertUnclaimed($class, $webhook->name, $owners, $routeNames);
            $this->assertPublished($class, $webhook);
            $this->assertEnveloped($class, $webhook);

            $owners[$webhook->name] = $class;

            $documented = new DocumentedWebhook(
                $class,
                $webhook,
                $this->tags->resolveWebhook($class, $this->schemaName($webhook)),
                $idsEnabled ? ($webhook->id ?? $webhook->name) : null,
            );

            foreach ($audiences as $audience) {

                if (!$this->audience->isClassInAudience($audience, $this->audiences->postureFor($audience), $class)) {
                    continue;
                }

                $byAudience[$audience][] = $documented;
            }
        }

        return $byAudience;
    }

    /**
     * Read the #[Webhook] the listed class declares.
     *
     * @param  string  $class
     * @return \SineMacula\ApiToolkit\OpenApi\Attributes\Webhook
     *
     * @phpstan-assert class-string $class
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function declaration(string $class): Webhook
    {
        if (!class_exists($class)) {
            throw new WebhookDeclarationException(sprintf(self::MISSING_MESSAGE, $class));
        }

        $attributes = (new \ReflectionClass($class))->getAttributes(Webhook::class);

        if ($attributes === []) {
            throw new WebhookDeclarationException(sprintf(self::UNDECLARED_MESSAGE, $class));
        }

        return $attributes[0]->newInstance();
    }

    /**
     * Assert that the webhook's name is taken by no earlier webhook and no
     * route.
     *
     * @param  string  $class
     * @param  string  $name
     * @param  array<string, string>  $owners
     * @param  array<string, int>  $routeNames
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function assertUnclaimed(string $class, string $name, array $owners, array $routeNames): void
    {
        if (isset($owners[$name])) {
            throw new WebhookDeclarationException(sprintf(self::SHARED_NAME_MESSAGE, $name, $owners[$name], $class));
        }

        if (isset($routeNames[$name])) {
            throw new WebhookDeclarationException(sprintf(self::ROUTE_NAME_MESSAGE, $name, $class));
        }
    }

    /**
     * Assert that the version a webhook is sent since is published, while
     * versioning is on.
     *
     * @param  string  $class
     * @param  \SineMacula\ApiToolkit\OpenApi\Attributes\Webhook  $webhook
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function assertPublished(string $class, Webhook $webhook): void
    {
        if ($webhook->since === null || !VersioningSettings::isEnabled() || VersioningSettings::registry()->find($webhook->since) !== null) {
            return;
        }

        throw new WebhookDeclarationException(sprintf(self::SINCE_MESSAGE, $webhook->name, $class, $webhook->since));
    }

    /**
     * Assert that a webhook describing the envelope's payload property has an
     * envelope configured.
     *
     * @param  string  $class
     * @param  \SineMacula\ApiToolkit\OpenApi\Attributes\Webhook  $webhook
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function assertEnveloped(string $class, Webhook $webhook): void
    {
        if ($webhook->dataDescription === null || OpenApiWebhookSettings::envelope() !== null) {
            return;
        }

        throw new WebhookDeclarationException(sprintf(self::ENVELOPELESS_MESSAGE, $webhook->name, $class));
    }

    /**
     * Name the component schema of a payload that is one registered resource.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Attributes\Webhook  $webhook
     * @return string|null
     */
    private function schemaName(Webhook $webhook): ?string
    {
        $classes = $webhook->classes() ?? [];

        if (count($classes) !== 1 || !$this->classes->isRegisteredResource($classes[0])) {
            return null;
        }

        return SchemaComponentName::fromResource($classes[0]);
    }
}
