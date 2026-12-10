<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleFileAudit;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedWebhook;
use SineMacula\ApiToolkit\OpenApi\Resolution\RoutePathFormResolver;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;
use Tests\Fixtures\OpenApi\PathResponseExampleController;
use Tests\Fixtures\OpenApi\Webhooks\UserCreatedWebhook;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the audit of the declared example files.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleFileAudit::class)]
final class ExampleFileAuditTest extends TestCase
{
    use WritesDocsDirectories;

    /**
     * Test that shared files named in any audience, and audience files named in
     * their own, pass.
     *
     * @return void
     */
    public function testNamedFilesPass(): void
    {
        $this->expectNotToPerformAssertions();

        $this->useDocsDirectory([
            'examples/auth/signed-in.json'                   => '{}',
            'examples/auth/remembered.json'                  => '{}',
            'examples/auth/pending.json'                     => '{}',
            'audiences/internal/examples/auth/pending.json'  => '{}',
            'audiences/public/examples/auth/remembered.json' => '{}',
            'audiences/retired/examples/'                    => '',
            'audiences/retired/notes.md'                     => 'Notes.',
        ]);

        (new ExampleFileAudit)->assert(new DocumentedRoutes([
            'public'   => [$this->route('/sign-in', 'signIn')],
            'internal' => [$this->route('/challenge', 'challenge')],
        ], false));
    }

    /**
     * Test that files named only by request and error examples pass.
     *
     * @return void
     */
    public function testFilesNamedByRequestAndErrorExamplesPass(): void
    {
        $this->expectNotToPerformAssertions();

        $this->useDocsDirectory([
            'examples/auth/sign-in-password.json' => '{}',
            'examples/auth/sign-in-passkey.json'  => '{}',
            'examples/auth/sign-in-422.json'      => '{}',
        ]);

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [$this->route('/sign-in', 'signIn', PathDeclaredExampleController::class)]], false));
    }

    /**
     * Test that a file named by a webhook's class passes only while that
     * webhook is in the audience.
     *
     * @return void
     */
    public function testFileNamedByAWebhookPassesOnlyInItsAudience(): void
    {
        $webhook = new DocumentedWebhook(UserCreatedWebhook::class, new Webhook('user.created', UserResource::class), 'Webhooks', null);

        $this->useDocsDirectory(['audiences/public/examples/webhooks/user-created.json' => '{}']);

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => []], false, ['public' => [$webhook]]));

        $dir = $this->useDocsDirectory(['audiences/public/examples/webhooks/user-created.json' => '{}']);

        $this->expectOrphan(sprintf(
            'The example file [%s/audiences/public/examples/webhooks/user-created.json] is named by no example declaration in the [public] audience.',
            $dir,
        ));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [], 'internal' => []], false, ['internal' => [$webhook]]));
    }

    /**
     * Test that a shared file no audience names fails.
     *
     * @return void
     */
    public function testSharedFileNamedNowhereFails(): void
    {
        $dir = $this->useDocsDirectory(['examples/auth/signed-in.json' => '{}', 'examples/auth/stale.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/examples/auth/stale.json] is named by no example declaration in any audience.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [], 'internal' => [$this->route('/sign-in', 'signIn')]], false));
    }

    /**
     * Test that an Example Object file no declaration names is an orphan,
     * though a raw file of the same name is named.
     *
     * @return void
     */
    public function testExampleObjectFileNamedNowhereFails(): void
    {
        $dir = $this->useDocsDirectory(['examples/auth/signed-in.json' => '{}', 'examples/auth/signed-in.example.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/examples/auth/signed-in.example.json] is named by no example declaration in any audience.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [$this->route('/sign-in', 'signIn')]], false));
    }

    /**
     * Test that an audience's file named only by another audience fails.
     *
     * @return void
     */
    public function testAudienceFileNamedOnlyElsewhereFails(): void
    {
        $dir = $this->useDocsDirectory(['audiences/public/examples/auth/pending.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/audiences/public/examples/auth/pending.json] is named by no example declaration in the [public] audience.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes([
            'internal' => [$this->route('/challenge', 'challenge')],
            'public'   => [$this->route('/sign-in', 'signIn')],
        ], false));
    }

    /**
     * Test that a file named only by an operation a later route overwrites is
     * an orphan.
     *
     * @return void
     */
    public function testFileNamedOnlyByAnOverwrittenOperationFails(): void
    {
        $dir = $this->useDocsDirectory(['examples/auth/pending.json' => '{}', 'examples/auth/signed-in.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/examples/auth/pending.json] is named by no example declaration in any audience.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [$this->route('/auth', 'challenge'), $this->route('/auth', 'queue')]], false));
    }

    /**
     * Test that a file of an audience outside the export fails.
     *
     * @return void
     */
    public function testFileOfAnUnconfiguredAudienceFails(): void
    {
        $dir = $this->useDocsDirectory(['audiences/empty/examples/' => '', 'audiences/staff/examples/auth/signed-in.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/audiences/staff/examples/auth/signed-in.json] belongs to the [staff] audience, which is not configured.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [$this->route('/sign-in', 'signIn')]], false));
    }

    /**
     * Test that shared files are audited before an audience's own.
     *
     * @return void
     */
    public function testSharedFilesAreAuditedFirst(): void
    {
        $dir = $this->useDocsDirectory(['audiences/public/examples/a.json' => '{}', 'examples/z.json' => '{}']);

        $this->expectOrphan(sprintf('The example file [%s/examples/z.json] is named by no example declaration in any audience.', $dir));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => []], false));
    }

    /**
     * Test that an invalid declaration in an audience other than the one
     * exported still fails.
     *
     * @return void
     */
    public function testInvalidDeclarationInAnyAudienceFails(): void
    {
        $this->useDocsDirectory();

        $this->expectException(ExampleDeclarationException::class);
        $this->expectExceptionMessage(sprintf('The response example [signed-in] is declared more than once on %s::duplicated.', PathResponseExampleController::class));

        (new ExampleFileAudit)->assert(new DocumentedRoutes(['public' => [], 'internal' => [$this->route('/sign-in', 'duplicated')]], false));
    }

    /**
     * Expect the audit to fail with the orphaned file message.
     *
     * @param  string  $message
     * @return void
     */
    private function expectOrphan(string $message): void
    {
        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessage($message);
    }

    /**
     * Build a documented GET route dispatching to an action of an example
     * controller.
     *
     * @param  string  $path
     * @param  string  $action
     * @param  class-string  $controller
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private function route(string $path, string $action, string $controller = PathResponseExampleController::class): DocumentedRoute
    {
        $route = new Route(['GET'], ltrim($path, '/'), [$controller, $action]);
        $form  = (new RoutePathFormResolver)->resolve($route)[0];

        return new DocumentedRoute($route, $controller, $action, $form, ['get'], null, 'Auth', [], null, false, $form->path, null);
    }
}
