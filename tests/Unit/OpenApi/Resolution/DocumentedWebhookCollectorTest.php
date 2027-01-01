<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhookCollector;
use SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\Webhooks\AuditLoggedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\DuplicateNameWebhook;
use Tests\Fixtures\OpenApi\Webhooks\PartnerSyncedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\PaymentFailedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UndeclaredWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\WebhookEnvelope;
use Tests\Fixtures\OpenApi\Webhooks\WebhookPingedWebhook;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\ResourceModels;
use Tests\TestCase;

/**
 * Tests for the documented webhook collector.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DocumentedWebhookCollector::class)]
final class DocumentedWebhookCollectorTest extends TestCase
{
    /** The message refusing a data description without an envelope */
    private const string ENVELOPELESS_MESSAGE = 'The webhook [webhook.pinged] on [' . WebhookPingedWebhook::class . '] declares dataDescription, but'
        . ' api-toolkit.openapi.webhooks.envelope configures no envelope.';

    /**
     * Test that each audience documents its webhooks in the configured order,
     * as their class-level directives and its posture decide.
     *
     * @return void
     */
    public function testEachAudienceDocumentsItsWebhooksInConfiguredOrder(): void
    {
        Config::set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => [], 'partner' => ['posture' => 'allowlist']]);
        Config::set('api-toolkit.openapi.webhooks.classes', [SessionStartedWebhook::class, UserUpdatedWebhook::class, PartnerSyncedWebhook::class, AuditLoggedWebhook::class]);

        $collected = $this->collect(['public', 'internal', 'partner']);

        self::assertSame(['public', 'internal', 'partner'], array_keys($collected));
        self::assertSame(['session.started', 'user.updated', 'partner.synced'], self::names($collected['public']));
        self::assertSame(['user.updated', 'partner.synced'], self::names($collected['internal']));
        self::assertSame(['partner.synced'], self::names($collected['partner']));
        self::assertSame($collected['public'][1], $collected['internal'][0]);
        self::assertSame(self::names($collected['public']), self::names($this->collect(['internal', 'public'])['public']));
    }

    /**
     * Test that a webhook carries its class, declaration and tag, the tag of a
     * single resource payload being its schema name.
     *
     * @return void
     */
    public function testWebhookCarriesItsClassDeclarationAndTag(): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class, SessionStartedWebhook::class, PaymentFailedWebhook::class]);

        [$updated, $started, $failed] = $this->collect(['public'])['public'];

        self::assertSame(UserUpdatedWebhook::class, $updated->class);
        self::assertSame('A user was updated', $updated->webhook->summary);
        self::assertSame('User', $updated->tag);
        self::assertSame('Sessions', $started->tag);
        self::assertSame('Webhooks', $failed->tag);
        self::assertSame('Webhooks', $this->collect(['public'], [])['public'][0]->tag);
    }

    /**
     * Test that a webhook takes its declared id, else its name, while ids are
     * on, and none while they are off.
     *
     * @return void
     */
    public function testOperationIdIsTheDeclaredIdElseTheNameWhileIdsAreOn(): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class, SessionStartedWebhook::class]);

        $ids = fn (): array => array_map(static fn (DocumentedWebhook $webhook): ?string => $webhook->operationId, $this->collect(['public'])['public']);

        self::assertSame([null, null], $ids());

        Config::set('api-toolkit.openapi.operation_ids', true);

        self::assertSame(['user.updated', 'sessionStarted'], $ids());
    }

    /**
     * Test that a webhook in no exported audience is still checked.
     *
     * @return void
     */
    public function testAWebhookInNoAudienceIsStillChecked(): void
    {
        $this->router()->get('audit', static fn (): null => null)->name('audit.logged');

        $this->assertRefused(
            [AuditLoggedWebhook::class],
            sprintf('The webhook name [audit.logged] on [%s] is also a route name, so a version change naming it would reach both.', AuditLoggedWebhook::class),
        );
    }

    /**
     * Test that a listed class that does not exist or declares no webhook is
     * refused.
     *
     * @return void
     */
    public function testListedClassMustExistAndDeclareAWebhook(): void
    {
        $this->assertRefused(
            ['App\Webhooks\Missing'],
            'The webhook class [App\Webhooks\Missing] listed in api-toolkit.openapi.webhooks.classes does not exist.',
        );

        $this->assertRefused(
            [UndeclaredWebhook::class],
            sprintf('The class [%s] listed in api-toolkit.openapi.webhooks.classes declares no #[Webhook].', UndeclaredWebhook::class),
        );
    }

    /**
     * Test that two webhooks sharing a name are refused.
     *
     * @return void
     */
    public function testTwoWebhooksSharingANameAreRefused(): void
    {
        $this->assertRefused(
            [UserUpdatedWebhook::class, DuplicateNameWebhook::class],
            sprintf('The webhook name [user.updated] is declared by both [%s] and [%s].', UserUpdatedWebhook::class, DuplicateNameWebhook::class),
        );
    }

    /**
     * Test that a webhook named as any route is refused, whether the route is
     * documented, undocumented or in another audience.
     *
     * @return void
     */
    public function testWebhookNamedAsAnyRouteIsRefused(): void
    {
        $message = sprintf('The webhook name [user.updated] on [%s] is also a route name, so a version change naming it would reach both.', UserUpdatedWebhook::class);

        $this->router()->get('users', [PathFixtureController::class, 'index'])->name('users.index');
        $this->router()->get('health', static fn (): null => null)->name('health');
        $this->router()->get('status', static fn (): null => null);

        Config::set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class]);

        self::assertCount(1, $this->collect(['public'])['public']);

        $this->router()->get('internal', static fn (): null => null)->name('user.updated')->undocumented(); // @phpstan-ignore method.notFound

        $this->assertRefused([UserUpdatedWebhook::class], $message);
    }

    /**
     * Test that a webhook sent since an unpublished version is refused while
     * versioning is on, and its version is ignored while it is off.
     *
     * @return void
     */
    public function testSinceMustNameAPublishedVersionWhileVersioningIsOn(): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', [PaymentFailedWebhook::class]);

        self::assertCount(1, $this->collect(['public'])['public']);

        Config::set('api-toolkit.versioning.enabled', true);
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01']]);

        $this->assertRefused(
            [PaymentFailedWebhook::class],
            sprintf('The webhook [invoice.payment_failed] on [%s] is sent since [2027-01-01], which is not a published API version.', PaymentFailedWebhook::class),
        );

        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01']]);

        self::assertCount(1, $this->collect(['public'])['public']);
    }

    /**
     * Test that a webhook describing its data property is refused without an
     * envelope, and collected with one beside a webhook that describes none.
     *
     * @return void
     */
    public function testDataDescriptionNeedsAnEnvelope(): void
    {
        $this->assertRefused([WebhookPingedWebhook::class], self::ENVELOPELESS_MESSAGE);

        Config::set('api-toolkit.openapi.webhooks.envelope', WebhookEnvelope::class);
        Config::set('api-toolkit.openapi.webhooks.classes', [UserUpdatedWebhook::class, WebhookPingedWebhook::class]);

        self::assertSame(['user.updated', 'webhook.pinged'], self::names($this->collect(['public'])['public']));
    }

    /**
     * Test that a webhook describing its data property is refused without an
     * envelope even when no audience is collected.
     *
     * @return void
     */
    public function testDataDescriptionNeedsAnEnvelopeInNoAudience(): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', [WebhookPingedWebhook::class]);

        $this->expectException(WebhookDeclarationException::class);
        $this->expectExceptionMessage(self::ENVELOPELESS_MESSAGE);

        $this->collect([]);
    }

    /**
     * Assert that collecting the listed classes fails with the message.
     *
     * @param  list<string>  $classes
     * @param  string  $message
     * @return void
     */
    private function assertRefused(array $classes, string $message): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', $classes);

        try {
            $this->collect(['public']);
        } catch (WebhookDeclarationException $exception) {
            self::assertSame($message, $exception->getMessage());

            return;
        }

        self::fail('The webhooks were collected.');
    }

    /**
     * Collect the webhooks of the given audiences.
     *
     * @param  list<string>  $audiences
     * @param  array<class-string, class-string>  $resourceMap
     * @return array<string, list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\WebhookDeclarationException
     */
    private function collect(array $audiences, array $resourceMap = [User::class => UserResource::class]): array
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn($resourceMap);
        $catalogue->method('getResourceModels')->willReturn(ResourceModels::of($resourceMap));

        return (new DocumentedWebhookCollector(
            $this->router(),
            new AudienceResolver,
            new AudienceConfiguration,
            new TagResolver,
            new ClassSchemaResolver($catalogue, new DefinedSchemaRegistry),
        ))->collect($audiences);
    }

    /**
     * List the names of the webhooks.
     *
     * @param  list<\SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook>  $webhooks
     * @return list<string>
     */
    private static function names(array $webhooks): array
    {
        return array_map(static fn (DocumentedWebhook $webhook): string => $webhook->webhook->name, $webhooks);
    }

    /**
     * Resolve the application router singleton.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
