<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use SineMacula\ApiToolkit\OpenApi\Builder\WebhookBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesSchema;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\SchemaReferenceException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\SchemaReferenceResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry;
use SineMacula\ApiToolkit\OpenApi\Schema\SchemaReference;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\OpenApi\Webhooks\ConfigurableEnvelope;
use Tests\Fixtures\OpenApi\Webhooks\EndpointTestedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\PayloadEnvelope;
use Tests\Fixtures\OpenApi\Webhooks\PaymentFailedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UndescribedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserCreatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserVerifiedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\WebhookEnvelope;
use Tests\Fixtures\OpenApi\Webhooks\WebhookPingedWebhook;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the webhook builder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(WebhookBuilder::class)]
final class WebhookBuilderTest extends TestCase
{
    use WritesDocsDirectories;

    /** The response every webhook lists by default */
    private const array ACCEPTED = ['2XX' => ['description' => 'The receiver accepted the request.']];

    /** An inline payload documenting itself */
    private const array INVOICE = ['type' => 'object', 'title' => 'Invoice', 'description' => 'An invoice.', 'properties' => ['id' => ['type' => 'string']]];

    /** The union the session webhook's payload exports */
    private const array SESSION_UNION = [
        'oneOf'         => [['$ref' => '#/components/schemas/SignedInShape'], ['$ref' => '#/components/schemas/MfaChallenge']],
        'discriminator' => ['propertyName' => 'status', 'mapping' => [
            'signed_in'    => '#/components/schemas/SignedInShape',
            'mfa_required' => '#/components/schemas/MfaChallenge',
        ]],
    ];

    /**
     * Clear the schema a test gave the configurable envelope.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        ConfigurableEnvelope::$schema = [];

        parent::tearDown();
    }

    /**
     * Test that no webhook builds nothing, even with a broken envelope
     * configured.
     *
     * @return void
     */
    public function testNoWebhookBuildsNothing(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', User::class);

        self::assertSame([], $this->builder()->build([], [], 'public'));
    }

    /**
     * Test that each webhook is a POST operation of its tag, summary,
     * description and id, its payload as a required JSON body.
     *
     * @return void
     */
    public function testEachWebhookIsAPostOperationOfItsPayload(): void
    {
        $registry = new DefinedSchemaRegistry;

        $built = $this->builder($registry)->build(
            [
                self::webhook(UserUpdatedWebhook::class, 'User', 'user.updated'),
                self::webhook(SessionStartedWebhook::class, 'Sessions'),
                self::webhook(PaymentFailedWebhook::class, 'Webhooks'),
            ],
            ['user.updated' => 'Sent when a user changes.', 'session.started' => ''],
            'public',
        );

        self::assertSame([
            'user.updated' => ['post' => [
                'tags'        => ['User'],
                'summary'     => 'A user was updated',
                'description' => 'Sent when a user changes.',
                'operationId' => 'user.updated',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]]],
                'responses'   => self::ACCEPTED,
            ]],
            'session.started' => ['post' => [
                'tags'        => ['Sessions'],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => self::SESSION_UNION]]],
                'responses'   => self::ACCEPTED,
            ]],
            'invoice.payment_failed' => ['post' => [
                'tags'        => ['Webhooks'],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                    'type'       => 'object',
                    'properties' => ['invoice' => ['type' => 'string', 'examples' => ['inv_1']]],
                    'required'   => ['invoice'],
                ]]]],
                'responses' => self::ACCEPTED,
            ]],
        ], $built);
        self::assertCount(2, $registry->classes());
    }

    /**
     * Test that the configured headers are referenced and the configured
     * responses listed on every webhook.
     *
     * @return void
     */
    public function testEveryWebhookReferencesTheHeadersAndListsTheResponses(): void
    {
        Config::set('api-toolkit.openapi.webhooks.headers', ['Webhook-Id' => [], 'Webhook-Signature' => ['description' => 'The signature.']]);
        Config::set('api-toolkit.openapi.webhooks.responses', [200 => 'Received.', 'default' => 'Retried later.']);

        $operation = $this->builder()->build([self::webhook(UserUpdatedWebhook::class)], [], 'public')['user.updated']['post'];

        self::assertSame(['tags', 'summary', 'parameters', 'requestBody', 'responses'], array_keys($operation));
        self::assertSame([['$ref' => '#/components/parameters/Webhook-Id'], ['$ref' => '#/components/parameters/Webhook-Signature']], $operation['parameters']);
        self::assertSame([200 => ['description' => 'Received.'], 'default' => ['description' => 'Retried later.']], $operation['responses']);
    }

    /**
     * Test that a webhook's own responses replace the configured ones for it
     * alone.
     *
     * @return void
     */
    public function testDeclaredResponsesReplaceTheConfiguredOnes(): void
    {
        Config::set('api-toolkit.openapi.webhooks.responses', [200 => 'Received.', 'default' => 'Retried later.']);

        $built = $this->builder()->build([self::webhook(EndpointTestedWebhook::class), self::webhook(UserUpdatedWebhook::class)], [], 'public');

        self::assertSame(
            ['2XX' => ['description' => 'The receiver is reachable.'], 'default' => ['description' => 'The test failed; it is not retried.']],
            $built['endpoint.tested']['post']['responses'],
        );
        self::assertSame([200 => ['description' => 'Received.'], 'default' => ['description' => 'Retried later.']], $built['user.updated']['post']['responses']);
    }

    /**
     * Test that the header components are added after the document's own, and
     * none while no header is configured.
     *
     * @return void
     */
    public function testHeaderComponentsAreAddedAfterTheDocumentsOwn(): void
    {
        $query = ['page' => ['name' => 'page', 'in' => 'query']];

        self::assertSame($query, $this->builder()->withParameters($query));

        Config::set('api-toolkit.openapi.webhooks.headers', [
            'Webhook-Id'        => [],
            'Webhook-Timestamp' => ['description' => 'When the request was signed.', 'schema' => ['type' => 'integer']],
        ]);

        self::assertSame([
            'page'              => ['name' => 'page', 'in' => 'query'],
            'Webhook-Id'        => ['name' => 'Webhook-Id', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
            'Webhook-Timestamp' => [
                'name'        => 'Webhook-Timestamp',
                'in'          => 'header',
                'description' => 'When the request was signed.',
                'required'    => true,
                'schema'      => ['type' => 'integer'],
            ],
        ], $this->builder()->withParameters($query));
    }

    /**
     * Test that a header named as a parameter component the document holds is
     * refused.
     *
     * @return void
     */
    public function testHeaderTakingAParameterComponentsNameIsRefused(): void
    {
        Config::set('api-toolkit.openapi.webhooks.headers', ['page' => []]);

        $this->expectException(WebhookDeclarationException::class);
        $this->expectExceptionMessage('The webhook header [page] in api-toolkit.openapi.webhooks.headers takes the name of a query parameter component.');

        $this->builder()->withParameters(['page' => ['name' => 'page', 'in' => 'query']]);
    }

    /**
     * Test that each body fills the envelope's data property with its payload
     * and pins the event property to its name, keeping the envelope's order,
     * closure and the event property's description.
     *
     * @return void
     */
    public function testEachBodyFillsTheEnvelope(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);
        Config::set('api-toolkit.openapi.webhooks.event_property', 'type');

        $built = $this->builder()->build([self::webhook(UserUpdatedWebhook::class), self::webhook(PaymentFailedWebhook::class)], [], 'public');

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'id'   => ['type' => 'string', 'examples' => ['evt_1']],
                'type' => ['description' => 'The event the request reports.', 'const' => 'user.updated'],
                'data' => ['description' => 'The resource the event happened to.', '$ref' => '#/components/schemas/User'],
            ],
            'required'             => ['id', 'type', 'data'],
            'additionalProperties' => false,
        ], $built['user.updated']['post']['requestBody']['content']['application/json']['schema']);
        self::assertSame(
            ['description' => 'The event the request reports.', 'const' => 'invoice.payment_failed'],
            $built['invoice.payment_failed']['post']['requestBody']['content']['application/json']['schema']['properties']['type'],
        );
    }

    /**
     * Test that each body fills the configured payload property beneath the
     * envelope's documentation of it and the webhook's data description,
     * leaving an ordinary data property as the envelope declares it.
     *
     * @return void
     */
    public function testEachBodyFillsTheConfiguredPayloadProperty(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', PayloadEnvelope::class);
        Config::set('api-toolkit.openapi.webhooks.payload_property', 'payload');
        Config::set('api-toolkit.openapi.webhooks.event_property', 'type');

        $built = $this->builder()->build([self::webhook(WebhookPingedWebhook::class), self::inline(self::INVOICE)], [], 'public');

        self::assertSame([
            'description' => 'Sent when a webhook is pinged.',
            'type'        => 'object',
            'properties'  => [
                'id'      => ['type' => 'string'],
                'type'    => ['description' => 'The event the request reports.', 'const' => 'webhook.pinged'],
                'data'    => ['type' => 'object', 'description' => 'Delivery metadata.'],
                'payload' => ['title' => 'Payload', 'description' => 'A reference to the pinged webhook.', '$ref' => '#/components/schemas/SignedInShape'],
            ],
            'required'             => ['id', 'type', 'data', 'payload'],
            'additionalProperties' => false,
        ], $built['webhook.pinged']['post']['requestBody']['content']['application/json']['schema']);
        self::assertSame(
            ['title' => 'Payload', 'description' => 'The resource the event happened to.', 'type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
            $built['invoice.payment_failed']['post']['requestBody']['content']['application/json']['schema']['properties']['payload'],
        );
    }

    /**
     * Test that an envelope without an event property only has its data filled.
     *
     * @return void
     */
    public function testEnvelopeWithoutAnEventPropertyOnlyFillsTheData(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);

        $schema = $this->builder()->build([self::webhook(UserUpdatedWebhook::class)], [], 'public')['user.updated']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(['type' => 'string', 'description' => 'The event the request reports.'], $schema['properties']['type']);
        self::assertSame(['description' => 'The resource the event happened to.', '$ref' => '#/components/schemas/User'], $schema['properties']['data']);
    }

    /**
     * Test that the envelope's title and description of data sit beside a class
     * payload's reference, and nothing else of its placeholder is kept.
     *
     * @return void
     */
    public function testEnvelopeDataDocumentationSitsBesideAReference(): void
    {
        self::useEnvelope(['title' => 'Subject', 'description' => 'What it happened to.', 'type' => 'object', 'examples' => [[]]]);

        self::assertSame(
            ['title' => 'Subject', 'description' => 'What it happened to.', '$ref' => '#/components/schemas/User'],
            $this->schema(self::webhook(UserUpdatedWebhook::class))['properties']['data'],
        );
    }

    /**
     * Test that the envelope's title and description of data override an inline
     * payload's own, which keeps the rest of its schema, and lead a union
     * payload.
     *
     * @return void
     */
    public function testEnvelopeDataDocumentationOverridesAnInlinePayloadsOwn(): void
    {
        self::useEnvelope(['title' => 'Subject', 'description' => 'What it happened to.']);

        self::assertSame(
            ['title' => 'Subject', 'description' => 'What it happened to.', 'type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
            $this->schema(self::inline(self::INVOICE))['properties']['data'],
        );
        self::assertSame(
            ['title' => 'Subject', 'description' => 'What it happened to.', ...self::SESSION_UNION],
            $this->schema(self::webhook(SessionStartedWebhook::class))['properties']['data'],
        );
    }

    /**
     * Test that an inline payload keeps its own title and description when the
     * envelope gives data none.
     *
     * @return void
     */
    public function testPayloadKeepsItsOwnDocumentationWhenTheEnvelopeGivesNone(): void
    {
        self::useEnvelope([]);

        self::assertSame(self::INVOICE, $this->schema(self::inline(self::INVOICE))['properties']['data']);
    }

    /**
     * Test that a webhook's data description replaces the envelope's and the
     * payload's in place, keeping the envelope's title.
     *
     * @return void
     */
    public function testDataDescriptionTakesPrecedenceOverTheEnvelopes(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);

        self::assertSame(
            ['description' => 'A reference to the pinged webhook.', '$ref' => '#/components/schemas/SignedInShape'],
            $this->schema(self::webhook(WebhookPingedWebhook::class))['properties']['data'],
        );

        self::useEnvelope(['title' => 'Subject', 'description' => 'What it happened to.']);

        self::assertSame(
            ['title' => 'Subject', 'description' => 'A reference to the pinged webhook.', '$ref' => '#/components/schemas/SignedInShape'],
            $this->schema(self::webhook(WebhookPingedWebhook::class))['properties']['data'],
        );

        self::useEnvelope([]);

        self::assertSame(
            ['description' => 'The failed invoice.', 'type' => 'object', 'title' => 'Invoice', 'properties' => ['id' => ['type' => 'string']]],
            $this->schema(self::inline(self::INVOICE, dataDescription: 'The failed invoice.'))['properties']['data'],
        );
    }

    /**
     * Test that a webhook's body description leads the enveloped body,
     * replacing the envelope's own and leaving the rest of it unchanged.
     *
     * @return void
     */
    public function testBodyDescriptionDescribesTheEnvelopedBody(): void
    {
        self::useEnvelope([], ['description' => 'An event.']);

        self::assertSame([
            'description' => 'Sent when a webhook is pinged.',
            'type'        => 'object',
            'properties'  => ['data' => ['description' => 'A reference to the pinged webhook.', '$ref' => '#/components/schemas/SignedInShape']],
            'required'    => ['data'],
        ], $this->schema(self::webhook(WebhookPingedWebhook::class)));
    }

    /**
     * Test that without an envelope a webhook's body description sits beside a
     * class payload's reference and replaces an inline payload's own.
     *
     * @return void
     */
    public function testBodyDescriptionDescribesThePayloadWithoutAnEnvelope(): void
    {
        $pinged = new DocumentedWebhook(WebhookPingedWebhook::class, new Webhook('webhook.pinged', SignedInShape::class, bodyDescription: 'Sent when pinged.'), 'Webhooks', null);

        self::assertSame(['description' => 'Sent when pinged.', '$ref' => '#/components/schemas/SignedInShape'], $this->schema($pinged));
        self::assertSame(
            ['description' => 'Sent when an invoice fails.', 'type' => 'object', 'title' => 'Invoice', 'properties' => ['id' => ['type' => 'string']]],
            $this->schema(self::inline(self::INVOICE, bodyDescription: 'Sent when an invoice fails.')),
        );
    }

    /**
     * Test that a class the envelope references is resolved in every body and
     * its component registered.
     *
     * @return void
     */
    public function testEnvelopeReferencesResolveInEveryBody(): void
    {
        ConfigurableEnvelope::$schema = [
            'type'       => 'object',
            'properties' => ['status' => SchemaReference::to(UserStatus::class), 'data' => []],
            'required'   => ['data'],
        ];

        Config::set('api-toolkit.openapi.webhooks.envelope', ConfigurableEnvelope::class);

        $enums = new EnumSchemaRegistry;
        $built = $this->builder(enums: $enums)->build([self::webhook(UserUpdatedWebhook::class), self::webhook(PaymentFailedWebhook::class)], [], 'public');

        foreach (['user.updated', 'invoice.payment_failed'] as $name) {
            self::assertSame(['$ref' => '#/components/schemas/UserStatus'], $built[$name]['post']['requestBody']['content']['application/json']['schema']['properties']['status']);
        }

        self::assertSame([UserStatus::class], $enums->classes());
    }

    /**
     * Test that references standing at the data and event properties pass the
     * contract and are replaced unresolved, whatever they name.
     *
     * @return void
     */
    public function testReferencesAtTheFilledPropertiesAreReplacedUnresolved(): void
    {
        ConfigurableEnvelope::$schema = [
            'type'       => 'object',
            'properties' => ['type' => SchemaReference::to(SignedInShape::class), 'data' => SchemaReference::to(PostResource::class)],
            'required'   => ['type', 'data'],
        ];

        Config::set('api-toolkit.openapi.webhooks.envelope', ConfigurableEnvelope::class);
        Config::set('api-toolkit.openapi.webhooks.event_property', 'type');

        $registry = new DefinedSchemaRegistry;
        $enums    = new EnumSchemaRegistry;
        $built    = $this->builder($registry, $enums)->build([self::webhook(UserUpdatedWebhook::class)], [], 'public');

        self::assertSame(
            ['type' => ['const' => 'user.updated'], 'data' => ['$ref' => '#/components/schemas/User']],
            $built['user.updated']['post']['requestBody']['content']['application/json']['schema']['properties'],
        );
        self::assertSame([], $registry->classes());
        self::assertSame([], $enums->classes());
    }

    /**
     * Test that an envelope referencing a class no component describes is
     * refused.
     *
     * @return void
     */
    public function testEnvelopeReferencingAnUndescribedClassIsRefused(): void
    {
        ConfigurableEnvelope::$schema = [
            'type'       => 'object',
            'properties' => ['post' => SchemaReference::to(PostResource::class), 'data' => []],
            'required'   => ['data'],
        ];

        Config::set('api-toolkit.openapi.webhooks.envelope', ConfigurableEnvelope::class);

        $this->expectException(SchemaReferenceException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of [%s] references [%s], which is neither a registered resource, a DefinesSchema nor an enum.',
            ConfigurableEnvelope::class,
            PostResource::class,
        ));

        $this->builder()->build([self::webhook(UserUpdatedWebhook::class)], [], 'public');
    }

    /**
     * Provide the envelope classes, or the schemas of an envelope, breaking
     * their contract.
     *
     * @return iterable<string, array{0: array<string, mixed>|string, 1: string|null, 2: string, 3?: string}>
     */
    public static function brokenEnvelopes(): iterable
    {
        yield 'not a schema' => [User::class, null, 'must implement ' . DefinesSchema::class];
        yield 'missing class' => ['App\Webhooks\Envelope', null, 'must implement ' . DefinesSchema::class];
        yield 'not an object' => [['type' => 'array'], null, 'must be an object schema'];
        yield 'untyped' => [['properties' => ['data' => []], 'required' => ['data']], null, 'must be an object schema'];

        $filled     = ['type' => 'object', 'properties' => ['data' => []], 'required' => ['data']];
        $undeclared = 'must declare and require the data property';

        foreach (['allOf', 'anyOf', 'oneOf', 'not', 'if', '$ref', 'examples', 'example'] as $keyword) {
            yield $keyword => [[...$filled, $keyword => []], null, 'must not declare ' . $keyword . ' at its top level'];
        }

        yield 'no data' => [[...$filled, 'properties' => []], null, $undeclared];
        yield 'scalar data' => [[...$filled, 'properties' => ['data' => true]], null, $undeclared];
        yield 'optional data' => [['type' => 'object', 'properties' => ['data' => []]], null, $undeclared];
        yield 'required not a list' => [[...$filled, 'required' => 'data'], null, $undeclared];
        yield 'no event' => [WebhookEnvelope::class, 'event', 'must declare and require the event property'];
        yield 'optional event' => [[...$filled, 'properties' => ['data' => [], 'event' => []]], 'event', 'must declare and require the event property'];
        yield 'no configured payload' => [$filled, null, 'must declare and require the payload property', 'payload'];
        yield 'optional configured payload' => [[...$filled, 'properties' => ['data' => [], 'payload' => []]], null, 'must declare and require the payload property', 'payload'];
    }

    /**
     * Test that an envelope breaking the contract a filled body relies on is
     * refused.
     *
     * @param  array<string, mixed>|string  $envelope
     * @param  string|null  $event
     * @param  string  $rule
     * @param  string  $payload
     * @return void
     */
    #[DataProvider('brokenEnvelopes')]
    public function testEnvelopeBreakingItsContractIsRefused(array|string $envelope, ?string $event, string $rule, string $payload = 'data'): void
    {
        if (is_array($envelope)) {
            ConfigurableEnvelope::$schema = $envelope;
            $envelope                     = ConfigurableEnvelope::class;
        }

        Config::set('api-toolkit.openapi.webhooks.envelope', $envelope);
        Config::set('api-toolkit.openapi.webhooks.payload_property', $payload);
        Config::set('api-toolkit.openapi.webhooks.event_property', $event);

        $this->expectException(WebhookDeclarationException::class);
        $this->expectExceptionMessage(sprintf('The webhook envelope [%s] in api-toolkit.openapi.webhooks.envelope %s.', $envelope, $rule));

        $this->builder()->build([self::webhook(UserUpdatedWebhook::class)], [], 'public');
    }

    /**
     * Test that a webhook's declared examples are read for the audience.
     *
     * @return void
     */
    public function testDeclaredExamplesAreReadForTheAudience(): void
    {
        $this->useDocsDirectory([
            'examples/webhooks/user-created.json'                    => '{"status": "signed_in"}',
            'audiences/internal/examples/webhooks/user-created.json' => '{"status": "internal"}',
        ]);

        $media = function (string $audience): string {
            $webhooks = $this->builder()->build([self::webhook(UserCreatedWebhook::class)], [], $audience);

            return json_encode($webhooks['user.created']['post']['requestBody']['content'], JSON_THROW_ON_ERROR);
        };

        $expected = static fn (string $status): string => json_encode(
            ['application/json' => ['schema' => ['$ref' => '#/components/schemas/SignedInShape'], 'examples' => ['created' => ['value' => ['status' => $status]]]]],
            JSON_THROW_ON_ERROR,
        );

        self::assertSame($expected('signed_in'), $media('public'));
        self::assertSame($expected('internal'), $media('internal'));
    }

    /**
     * Test that a webhook example read from an Example Object file keeps its
     * summary and description.
     *
     * @return void
     */
    public function testExampleObjectFileKeepsItsSummaryAndDescription(): void
    {
        $this->useDocsDirectory([
            'examples/webhooks/user-verified.example.json' => '{"summary": "Verified", "description": "The user confirmed their email.", "value": {"status": "verified"}}',
        ]);

        $webhooks = $this->builder()->build([self::webhook(UserVerifiedWebhook::class)], [], 'public');

        self::assertSame(
            json_encode(['verified' => ['summary' => 'Verified', 'description' => 'The user confirmed their email.', 'value' => ['status' => 'verified']]], JSON_THROW_ON_ERROR),
            json_encode($webhooks['user.verified']['post']['requestBody']['content']['application/json']['examples'], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Test that a payload naming a class that is neither a registered resource
     * nor a DefinesSchema is refused.
     *
     * @return void
     */
    public function testPayloadNamingAnIndescribableClassIsRefused(): void
    {
        $this->expectException(WebhookDeclarationException::class);
        $this->expectExceptionMessage(sprintf(
            'The webhook [user.undescribed] on [%s] cannot be documented: its payload names a class that is neither a registered resource nor a DefinesSchema.',
            UndescribedWebhook::class,
        ));

        $webhook = new DocumentedWebhook(UndescribedWebhook::class, new Webhook('user.undescribed', [SignedInShape::class, \stdClass::class]), 'Webhooks', null);

        $this->builder()->build([$webhook], [], 'public');
    }

    /**
     * Document the webhook its class declares.
     *
     * @param  class-string  $class
     * @param  string  $tag
     * @param  string|null  $operationId
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook
     */
    private static function webhook(string $class, string $tag = 'Webhooks', ?string $operationId = null): DocumentedWebhook
    {
        $webhook = (new \ReflectionClass($class))->getAttributes(Webhook::class)[0]->newInstance();

        return new DocumentedWebhook($class, $webhook, $tag, $operationId);
    }

    /**
     * Document a webhook carrying the inline payload.
     *
     * @param  array<string, mixed>  $payload
     * @param  string|null  $bodyDescription
     * @param  string|null  $dataDescription
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook
     */
    private static function inline(array $payload, ?string $bodyDescription = null, ?string $dataDescription = null): DocumentedWebhook
    {
        return new DocumentedWebhook(
            PaymentFailedWebhook::class,
            new Webhook('invoice.payment_failed', $payload, bodyDescription: $bodyDescription, dataDescription: $dataDescription),
            'Webhooks',
            null,
        );
    }

    /**
     * Configure an envelope whose data placeholder is the given schema.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $keywords
     * @return void
     */
    private static function useEnvelope(array $data, array $keywords = []): void
    {
        ConfigurableEnvelope::$schema = [...$keywords, 'type' => 'object', 'properties' => ['data' => $data], 'required' => ['data']];

        Config::set('api-toolkit.openapi.webhooks.envelope', ConfigurableEnvelope::class);
    }

    /**
     * Build the body schema of the webhook.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook  $webhook
     * @return array<array-key, mixed>
     */
    private function schema(DocumentedWebhook $webhook): array
    {
        $schema = $this->builder()->build([$webhook], [], 'public')[$webhook->webhook->name]['post']['requestBody']['content']['application/json']['schema'];

        self::assertIsArray($schema);

        return $schema;
    }

    /**
     * Build the builder over a catalogue mapping the user to its resource.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry  $registry
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\EnumSchemaRegistry  $enums
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\WebhookBuilder
     */
    private function builder(DefinedSchemaRegistry $registry = new DefinedSchemaRegistry, EnumSchemaRegistry $enums = new EnumSchemaRegistry): WebhookBuilder
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([User::class => UserResource::class]);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of([User::class => UserResource::class]));

        $classes = new ClassSchemaResolver($catalogue, $registry);

        return new WebhookBuilder($classes, new SchemaReferenceResolver($classes, $enums));
    }
}
