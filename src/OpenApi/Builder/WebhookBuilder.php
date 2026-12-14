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
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;

/**
 * Builds the webhooks object from an audience's documented webhooks, and the
 * header parameters every webhook request carries.
 *
 * Each body is the webhook's payload, or the configured envelope with its
 * payload property (`data` unless configured) replaced by the payload and its
 * event property pinned to the webhook's name. The envelope's `title` and
 * `description` of that property are kept, and the webhook's own descriptions
 * of its body and that property win. A webhook describes a request the receiver
 * gets, so it lists only its own or the configured responses, and no security
 * or servers.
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

    /** The keywords of the envelope's payload placeholder a filled body keeps */
    private const array PLACEHOLDER_DOCUMENTATION = ['title' => true, 'description' => true];

    /** The top-level keywords an envelope must not declare, since no filled body could honour them */
    private const array CLOSED_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'not', 'if', '$ref', 'examples', 'example'];

    /** The message for a payload class that is neither a resource nor a shape */
    private const string UNDESCRIBED_MESSAGE = 'The webhook [%s] on [%s] cannot be documented: its payload names a class that is neither a registered resource'
        . ' nor a DefinesSchema.';

    /** The message for a header named as a parameter component the document already holds */
    private const string TAKEN_HEADER_MESSAGE = 'The webhook header [%s] in api-toolkit.openapi.webhooks.headers takes the name of a query parameter component.';

    /** The message for an envelope breaking its contract */
    private const string ENVELOPE_MESSAGE = 'The webhook envelope [%s] in api-toolkit.openapi.webhooks.envelope %s.';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver  $classes
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver  $references
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver  $declarations
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory  $files
     */
    public function __construct(

        /** The resolver of the schema a payload's classes describe. */
        private ClassSchemaResolver $classes,

        /** The resolver of the classes the envelope's schema references. */
        private SchemaReferenceResolver $references,

        /** The resolver of the examples a webhook's class declares. */
        private ExampleDeclarationResolver $declarations = new ExampleDeclarationResolver,

        /** The directory the declared example files are read from. */
        private ExampleDirectory $files = new ExampleDirectory,
    ) {}

    /**
     * Build the webhooks object from the webhooks, in order, each a single POST
     * operation.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @param  array<string, string>  $descriptions
     * @param  string  $audience
     * @return array<string, array{post: array<string, mixed>}>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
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
            $operation['responses']   = array_map(
                static fn (string $description): array => ['description' => $description],
                $webhook->webhook->responses ?? OpenApiWebhookSettings::responses(),
            );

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
            $examples[$example->name] = $this->files->read($example->file, $audience)->toArray();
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
            return self::described($payload, $webhook->webhook->bodyDescription);
        }

        /** @var array<string, array<string, mixed>> $properties */
        $properties      = $envelope['properties'];
        $payloadProperty = OpenApiWebhookSettings::payloadProperty();
        $event           = OpenApiWebhookSettings::eventProperty();
        $placeholder     = $properties[$payloadProperty];

        if ($webhook->webhook->dataDescription !== null) {
            $placeholder['description'] = $webhook->webhook->dataDescription;
        }

        $properties[$payloadProperty] = $placeholder + $payload;

        if ($event !== null) {
            $properties[$event] += ['const' => $webhook->webhook->name];
        }

        $envelope['properties'] = $properties;

        return self::described($envelope, $webhook->webhook->bodyDescription);
    }

    /**
     * Lead the schema with the description, replacing its own, or return it
     * unchanged without one.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  string|null  $description
     * @return array<array-key, mixed>
     */
    private static function described(array $schema, ?string $description): array
    {
        return $description === null ? $schema : ['description' => $description] + $schema;
    }

    /**
     * Read the configured envelope's schema with the properties each body fills
     * cleared to the documentation it keeps and its references resolved, or
     * null when none is configured, failing when it breaks the contract a
     * filled body relies on.
     *
     * @return array<string, mixed>|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException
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
        $broken = self::brokenRule($schema);

        if ($broken !== null) {
            throw new WebhookDeclarationException(sprintf(self::ENVELOPE_MESSAGE, $class, $broken));
        }

        /** @var array<string, mixed> $properties */
        $properties      = $schema['properties'];
        $payloadProperty = OpenApiWebhookSettings::payloadProperty();
        $event           = OpenApiWebhookSettings::eventProperty();

        $properties[$payloadProperty] = is_array($properties[$payloadProperty]) ? array_intersect_key($properties[$payloadProperty], self::PLACEHOLDER_DOCUMENTATION) : [];

        if ($event !== null) {
            $properties[$event] = is_array($properties[$event]) ? array_intersect_key($properties[$event], ['description' => true]) : [];
        }

        $schema['properties'] = $properties;

        return $this->references->resolve($schema, $class);
    }

    /**
     * Name the rule of the envelope contract the schema breaks, or null when it
     * keeps them all.
     *
     * @param  array<string, mixed>  $schema
     * @return string|null
     */
    private static function brokenRule(array $schema): ?string
    {
        $required   = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $closed     = array_values(array_intersect(self::CLOSED_KEYWORDS, array_keys($schema)));
        $undeclared = array_values(array_filter(
            [OpenApiWebhookSettings::payloadProperty(), OpenApiWebhookSettings::eventProperty()],
            static fn (?string $property): bool => $property !== null && (!self::declares($schema, $property) || !in_array($property, $required, true)),
        ));

        $broken = array_filter([
            ($schema['type'] ?? null) === 'object' ? null : 'must be an object schema',
            $closed                   === [] ? null : 'must not declare ' . $closed[0] . ' at its top level',
            $undeclared               === [] ? null : 'must declare and require the ' . $undeclared[0] . ' property',
        ]);

        return array_values($broken)[0] ?? null;
    }

    /**
     * Determine whether the schema declares the property as a schema or a
     * reference.
     *
     * @param  array<string, mixed>  $schema
     * @param  string  $property
     * @return bool
     */
    private static function declares(array $schema, string $property): bool
    {
        $declared = $schema['properties'][$property] ?? null;

        return is_array($declared) || $declared instanceof SchemaReference;
    }
}
