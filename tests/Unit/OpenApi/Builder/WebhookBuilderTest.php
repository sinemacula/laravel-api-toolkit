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
use Tests\Fixtures\OpenApi\Webhooks\PaymentFailedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UndescribedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserCreatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserVerifiedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\WebhookEnvelope;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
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
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                    'oneOf'         => [['$ref' => '#/components/schemas/SignedInShape'], ['$ref' => '#/components/schemas/MfaChallenge']],
                    'discriminator' => ['propertyName' => 'status', 'mapping' => [
                        'signed_in'    => '#/components/schemas/SignedInShape',
                        'mfa_required' => '#/components/schemas/MfaChallenge',
                    ]],
                ]]]],
                'responses' => self::ACCEPTED,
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
                'data' => ['$ref' => '#/components/schemas/User'],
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
     * Test that an envelope without an event property only has its data filled.
     *
     * @return void
     */
    public function testEnvelopeWithoutAnEventPropertyOnlyFillsTheData(): void
    {
        Config::set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);

        $schema = $this->builder()->build([self::webhook(UserUpdatedWebhook::class)], [], 'public')['user.updated']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame(['type' => 'string', 'description' => 'The event the request reports.'], $schema['properties']['type']);
        self::assertSame(['$ref' => '#/components/schemas/User'], $schema['properties']['data']);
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
     * @return iterable<string, array{array<string, mixed>|string, string|null, string}>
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
    }

    /**
     * Test that an envelope breaking the contract a filled body relies on is
     * refused.
     *
     * @param  array<string, mixed>|string  $envelope
     * @param  string|null  $event
     * @param  string  $rule
     * @return void
     */
    #[DataProvider('brokenEnvelopes')]
    public function testEnvelopeBreakingItsContractIsRefused(array|string $envelope, ?string $event, string $rule): void
    {
        if (is_array($envelope)) {
            ConfigurableEnvelope::$schema = $envelope;
            $envelope                     = ConfigurableEnvelope::class;
        }

        Config::set('api-toolkit.openapi.webhooks.envelope', $envelope);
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

        $classes = new ClassSchemaResolver($catalogue, $registry);

        return new WebhookBuilder($classes, new SchemaReferenceResolver($classes, $enums));
    }
}
