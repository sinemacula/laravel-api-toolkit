<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver;
use Tests\Fixtures\OpenApi\Billing\InvoiceController;
use Tests\Fixtures\OpenApi\PathInvokableController;
use Tests\Fixtures\OpenApi\PathPlainController;
use Tests\Fixtures\OpenApi\PathTaggedController;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\TestCase;

/**
 * Tests for the tag resolver.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TagResolver::class)]
final class TagResolverTest extends TestCase
{
    /** @var \SineMacula\ApiToolkit\OpenApi\Resolution\TagResolver */
    private TagResolver $resolver;

    /**
     * Set up the resolver under test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new TagResolver;
    }

    /**
     * Test that a method-level tag wins over the class-level tag.
     *
     * @return void
     */
    public function testMethodTagOverridesClassTag(): void
    {
        self::assertSame('Reports', $this->resolver->resolve(
            PathTaggedController::class,
            'report',
            $this->route('reports'),
            null,
        ));
    }

    /**
     * Test that the class-level tag is used when the action declares none.
     *
     * @return void
     */
    public function testClassTagUsedWhenMethodHasNone(): void
    {
        self::assertSame('Widgets', $this->resolver->resolve(
            PathTaggedController::class,
            'index',
            $this->route('widgets'),
            null,
        ));
    }

    /**
     * Test that an explicit tag overrides the resource schema name.
     *
     * @return void
     */
    public function testExplicitTagOverridesSchemaName(): void
    {
        self::assertSame('Widgets', $this->resolver->resolve(
            PathTaggedController::class,
            'index',
            $this->route('widgets'),
            'User',
        ));
    }

    /**
     * Test that a class tag is still found when the action method is unknown.
     *
     * @return void
     */
    public function testUnknownMethodFallsBackToClassTag(): void
    {
        self::assertSame('Widgets', $this->resolver->resolve(
            PathTaggedController::class,
            'missing',
            $this->route('widgets'),
            null,
        ));
    }

    /**
     * Test that the resource schema name is used when no attribute applies.
     *
     * @return void
     */
    public function testSchemaNameUsedWhenNoAttribute(): void
    {
        self::assertSame('User', $this->resolver->resolve(
            PathPlainController::class,
            'index',
            $this->route('plain'),
            'User',
        ));
    }

    /**
     * Test that the controller basename, minus "Controller", is the default.
     *
     * @return void
     */
    public function testControllerBasenameUsedWithoutSuffix(): void
    {
        self::assertSame('PathInvokable', $this->resolver->resolve(
            PathInvokableController::class,
            '__invoke',
            $this->route('widgets'),
            null,
        ));
    }

    /**
     * Test that a closure route takes its tag from the first literal segment.
     *
     * @return void
     */
    public function testClosureDerivesTagFromUriSegment(): void
    {
        self::assertSame('health', $this->resolver->resolve(
            null,
            \Closure::class,
            $this->route('health/{check}'),
            null,
        ));
    }

    /**
     * Test that a closure route without a literal segment uses the default.
     *
     * @return void
     */
    public function testClosureWithoutLiteralSegmentFallsBackToDefault(): void
    {
        self::assertSame('default', $this->resolver->resolve(
            null,
            \Closure::class,
            $this->route('{any}'),
            null,
        ));
    }

    /**
     * Test that a controller under a mapped namespace takes its tag, even for
     * an action it inherits from a class in another namespace.
     *
     * @return void
     */
    public function testNamespaceMapTagsAControllerUnderItsPrefix(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        self::assertSame('Billing', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Test that a prefix covers controllers in namespaces nested beneath it.
     *
     * @return void
     */
    public function testNamespaceMapCoversNestedNamespaces(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi' => 'OpenApi']);

        self::assertSame('OpenApi', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Provide one map of nested prefixes in both declaration orders.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function nestedPrefixProvider(): iterable
    {
        yield 'shorter first' => [['Tests\Fixtures\OpenApi\\' => 'OpenApi', 'Tests\Fixtures\OpenApi\Billing' => 'Billing']];
        yield 'longer first' => [['Tests\Fixtures\OpenApi\Billing' => 'Billing', 'Tests\Fixtures\OpenApi\\' => 'OpenApi']];
    }

    /**
     * Test that the longest matching prefix wins whatever the declaration
     * order, and a shorter one still covers its nested namespaces.
     *
     * @param  array<string, string>  $namespaces
     * @return void
     */
    #[DataProvider('nestedPrefixProvider')]
    public function testLongestMatchingPrefixWins(array $namespaces): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', $namespaces);

        self::assertSame('Billing', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
        self::assertSame('OpenApi', $this->resolver->resolve(PathPlainController::class, 'index', $this->route('plain'), null));
    }

    /**
     * Test that a prefix ending part way through a namespace segment does not
     * match.
     *
     * @return void
     */
    public function testPartialSegmentPrefixDoesNotMatch(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Bill' => 'Bill']);

        self::assertSame('Invoice', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Test that a prefix differing from the namespace only in case does not
     * match.
     *
     * @return void
     */
    public function testNamespaceMatchIsCaseSensitive(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['tests\fixtures\openapi\billing' => 'Billing']);

        self::assertSame('Invoice', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Test that a key naming the controller class itself is a namespace that
     * does not contain it.
     *
     * @return void
     */
    public function testKeyNamingTheControllerClassDoesNotMatchIt(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', [InvoiceController::class => 'Invoices']);

        self::assertSame('Invoice', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Test that a class-level tag overrides the namespace map.
     *
     * @return void
     */
    public function testClassTagOverridesTheNamespaceMap(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi' => 'OpenApi']);

        self::assertSame('Widgets', $this->resolver->resolve(PathTaggedController::class, 'index', $this->route('widgets'), null));
    }

    /**
     * Test that a method-level tag overrides the namespace map.
     *
     * @return void
     */
    public function testMethodTagOverridesTheNamespaceMap(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi' => 'OpenApi']);

        self::assertSame('Reports', $this->resolver->resolve(PathTaggedController::class, 'report', $this->route('reports'), null));
    }

    /**
     * Test that the namespace map overrides the resource schema name.
     *
     * @return void
     */
    public function testNamespaceMapOverridesSchemaName(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        self::assertSame('Billing', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), 'User'));
    }

    /**
     * Test that a controller outside every mapped namespace keeps the schema
     * name and basename fallbacks.
     *
     * @return void
     */
    public function testUnmappedControllerKeepsSchemaAndBasenameFallbacks(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        self::assertSame('User', $this->resolver->resolve(PathPlainController::class, 'index', $this->route('plain'), 'User'));
        self::assertSame('PathInvokable', $this->resolver->resolve(PathInvokableController::class, '__invoke', $this->route('widgets'), null));
    }

    /**
     * Test that the namespace map is read afresh on each resolution.
     *
     * @return void
     */
    public function testNamespaceMapChangedAtRuntimeIsSeenOnTheNextResolution(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Billing']);

        self::assertSame('Billing', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));

        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Billing' => 'Invoicing']);

        self::assertSame('Invoicing', $this->resolver->resolve(InvoiceController::class, 'index', $this->route('invoices'), null));
    }

    /**
     * Test that a closure route keeps its URI tag under a map covering the
     * namespace it is declared in.
     *
     * @return void
     */
    public function testClosureIgnoresTheNamespaceMap(): void
    {
        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests' => 'Tests']);

        self::assertSame('health', $this->resolver->resolve(null, \Closure::class, $this->route('health'), null));
    }

    /**
     * Test that a webhook takes its class's tag, else its namespace's, else its
     * payload's schema name, else the webhooks tag.
     *
     * @return void
     */
    public function testWebhookTagFallsBackInOrder(): void
    {
        self::assertSame('Sessions', $this->resolver->resolveWebhook(SessionStartedWebhook::class, 'Session'));
        self::assertSame('User', $this->resolver->resolveWebhook(UserUpdatedWebhook::class, 'User'));
        self::assertSame('Webhooks', $this->resolver->resolveWebhook(UserUpdatedWebhook::class, null));

        Config::set('api-toolkit.openapi.tag_namespaces', ['Tests\Fixtures\OpenApi\Webhooks' => 'Events']);

        self::assertSame('Sessions', $this->resolver->resolveWebhook(SessionStartedWebhook::class, 'Session'));
        self::assertSame('Events', $this->resolver->resolveWebhook(UserUpdatedWebhook::class, 'User'));
    }

    /**
     * Build a GET route for the given URI backed by a closure.
     *
     * @param  string  $uri
     * @return \Illuminate\Routing\Route
     */
    private function route(string $uri): Route
    {
        return new Route(['GET'], $uri, static fn (): null => null);
    }
}
