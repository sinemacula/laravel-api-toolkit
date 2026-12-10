<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Builder;

use SineMacula\ApiToolkit\Config\OpenApiWebhookSettings;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory;
use SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver;

/**
 * Builds the webhooks object from an audience's documented webhooks, and the
 * header parameters every webhook request carries.
 *
 * Each body is the webhook's payload, or the configured envelope with its
 * `data` property replaced by the payload and its event property pinned to the
 * webhook's name. A webhook describes a request the receiver gets, so it lists
 * only the configured responses, and no security or servers.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class WebhookBuilder
{
    /** The path prefix under which parameter components are referenced */
    private const string PARAMETER_REF_PREFIX = '#/components/parameters/';

    /** The media type every webhook body is sent under */
    private const string MEDIA_TYPE = SuccessResponseBuilder::MEDIA_TYPE;

    /** The envelope property the payload fills */
    private const string DATA_PROPERTY = 'data';

    /** The top-level keywords an envelope must not declare, since no filled body could honour them */
    private const array CLOSED_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'not', 'if', '$ref', 'examples', 'example'];

    /** The message for a payload class that is neither a resource nor a shape */
    private const string UNDESCRIBED_MESSAGE = 'The webhook [%s] on [%s] cannot be documented: its payload names a class that is neither a registered resource nor a DefinesSchema.';

    /** The message for a header named as a parameter component the document already holds */
    private const string TAKEN_HEADER_MESSAGE = 'The webhook header [%s] in api-toolkit.openapi.webhooks.headers takes the name of a query parameter component.';

    /** The message for an envelope breaking its contract */
    private const string ENVELOPE_MESSAGE = 'The webhook envelope [%s] in api-toolkit.openapi.webhooks.envelope %s.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver  $classes
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver  $declarations
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory  $files
     */
    public function __construct(

        /** The resolver of the schema a payload's classes describe. */
        private ClassSchemaResolver $classes,

        /** The resolver of the examples a webhook's class declares. */
        private ExampleDeclarationResolver $declarations = new ExampleDeclarationResolver,

        /** The directory the declared example files are read from. */
        private ExampleDirectory $files = new ExampleDirectory,
    ) {}

    /**
     * Build the webhooks object from the webhooks, in order, each a single
     * POST operation.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @param  array<string, string>  $descriptions
     * @param  string  $audience
     * @return array<string, array{post: array<string, mixed>}>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    public function build(array $webhooks, array $descriptions, string $audience): array
    {
        if ($webhooks === []) {
            return [];
        }

        $envelope = $this->envelope();
        $headers  = array_map(static fn (string $name): array => ['$ref' => self::PARAMETER_REF_PREFIX . $name], array_keys(OpenApiWebhookSettings::headers()));
        $built    = [];

        foreach ($webhooks as $webhook) {

            $operation = ['tags' => [$webhook->tag]] + $this->documentation($webhook, $descriptions);

            if ($headers !== []) {
                $operation['parameters'] = $headers;
            }

            $operation['requestBody'] = ['required' => true, 'content' => [self::MEDIA_TYPE => $this->media($webhook, $envelope, $audience)]];
            $operation['responses']   = array_map(static fn (string $description): array => ['description' => $description], OpenApiWebhookSettings::responses());

            $built[$webhook->webhook->name] = ['post' => $operation];
        }

        return $built;
    }

    /**
     * Add the header parameter components every webhook references to the
     * document's parameter components, refusing a name one already takes.
     *
     * @param  array<string, array<string, mixed>>  $parameters
     * @return array<string, array<string, mixed>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    public function withParameters(array $parameters): array
    {
        foreach (OpenApiWebhookSettings::headers() as $name => $header) {

            if (array_key_exists($name, $parameters)) {
                throw new WebhookDeclarationException(sprintf(self::TAKEN_HEADER_MESSAGE, $name));
            }

            $parameters[$name] = [
                'name' => $name,
                'in'   => 'header',
                ...$header['description'] === null ? [] : ['description' => $header['description']],
                'required' => true,
                'schema'   => $header['schema'],
            ];
        }

        return $parameters;
    }

    /**
     * Resolve the summary, description and operationId of the webhook.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook  $webhook
     * @param  array<string, string>  $descriptions
     * @return array<string, string>
     */
    private function documentation(DocumentedWebhook $webhook, array $descriptions): array
    {
        $documentation = [];
        $description   = $descriptions[$webhook->webhook->name] ?? '';

        if ($webhook->webhook->summary !== null) {
            $documentation['summary'] = $webhook->webhook->summary;
        }

        if ($description !== '') {
            $documentation['description'] = $description;
        }

        if ($webhook->operationId !== null) {
            $documentation['operationId'] = $webhook->operationId;
        }

        return $documentation;
    }

    /**
     * Build the media type object of the webhook's body, with the examples its
     * class declares.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook  $webhook
     * @param  array<string, mixed>|null  $envelope
     * @param  string  $audience
     * @return array<string, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function media(DocumentedWebhook $webhook, ?array $envelope, string $audience): array
    {
        $media    = ['schema' => $this->body($webhook, $envelope)];
        $examples = [];

        foreach ($this->declarations->webhookRequests($webhook->class) as $example) {
            $examples[$example->name] = ['value' => $this->files->read($example->file, $audience)];
        }

        return $examples === [] ? $media : [...$media, 'examples' => $examples];
    }

    /**
     * Build the webhook's body: its payload, filled into the envelope if one is
     * configured.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook  $webhook
     * @param  array<string, mixed>|null  $envelope
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function body(DocumentedWebhook $webhook, ?array $envelope): array
    {
        $classes = $webhook->webhook->classes();
        $payload = $classes === null
            ? (array) $webhook->webhook->payload
            : $this->classes->schemaFor($classes) ?? throw new WebhookDeclarationException(sprintf(self::UNDESCRIBED_MESSAGE, $webhook->webhook->name, $webhook->class));

        if ($envelope === null) {
            return $payload;
        }

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $envelope['properties'];
        $event      = OpenApiWebhookSettings::eventProperty();

        $properties[self::DATA_PROPERTY] = $payload;

        if ($event !== null) {
            $properties[$event] = array_intersect_key($properties[$event], ['description' => true]) + ['const' => $webhook->webhook->name];
        }

        $envelope['properties'] = $properties;

        return $envelope;
    }

    /**
     * Read the configured envelope's schema, or null when none is configured,
     * failing when it breaks the contract a filled body relies on.
     *
     * @return array<string, mixed>|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function envelope(): ?array
    {
        $class = OpenApiWebhookSettings::envelope();

        if ($class === null) {
            return null;
        }

        if (!is_subclass_of($class, DefinesSchema::class)) {
            throw new WebhookDeclarationException(sprintf(self::ENVELOPE_MESSAGE, $class, 'must implement ' . DefinesSchema::class));
        }

        $schema = $class::schema();

        if (($schema['type'] ?? null) !== 'object') {
            throw new WebhookDeclarationException(sprintf(self::ENVELOPE_MESSAGE, $class, 'must be an object schema'));
        }

        foreach (self::CLOSED_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                throw new WebhookDeclarationException(sprintf(self::ENVELOPE_MESSAGE, $class, 'must not declare ' . $keyword . ' at its top level'));
            }
        }

        foreach (array_filter([self::DATA_PROPERTY, OpenApiWebhookSettings::eventProperty()], is_string(...)) as $property) {
            if (!is_array($schema['properties'][$property] ?? null) || !is_array($schema['required'] ?? null) || !in_array($property, $schema['required'], true)) {
                throw new WebhookDeclarationException(sprintf(self::ENVELOPE_MESSAGE, $class, 'must declare and require the ' . $property . ' property'));
            }
        }

        return $schema;
    }
}
