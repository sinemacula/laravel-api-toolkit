<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Fixtures\Enums\SerialisedStatus;
use Tests\Fixtures\Enums\TicketPriority;
use Tests\Fixtures\Enums\UserStatus;
use Tests\Fixtures\Enums\VerificationMethod;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the collector of the enums each audience's document references.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ReferencedEnumCollector::class)]
final class ReferencedEnumCollectorTest extends TestCase
{
    /**
     * Test that each audience collects only the enums its document references.
     *
     * @return void
     */
    public function testCollectsTheEnumsEachAudienceReferences(): void
    {
        Config::set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $this->router()->get('statuses/{status}', static fn (UserStatus $status): string => $status->value)->notDocumentedIn('internal'); // @phpstan-ignore method.notFound
        $this->router()->get('priorities/{priority}', static fn (TicketPriority $priority): string => $priority->value);
        $this->router()->get('serialised/{status}', static fn (SerialisedStatus $status): string => $status->value)->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        self::assertSame([
            'public'   => [UserStatus::class, TicketPriority::class],
            'internal' => [TicketPriority::class, SerialisedStatus::class],
        ], $this->collector()->collect());
    }

    /**
     * Test that an enum only a schema the audience's document prunes references
     * is not collected for that audience.
     *
     * @return void
     */
    public function testLeavesOutAnEnumOfASchemaTheDocumentPrunes(): void
    {
        Config::set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class, Organization::class => OrganizationResource::class]);

        $this->router()->get('users', [PathFixtureController::class, 'index'])->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        self::assertSame(['public' => [], 'internal' => [UserStatus::class]], $this->collector()->collect());
    }

    /**
     * Test that an enum reached only through a declared shape's reference is
     * collected for the audience reaching the shape.
     *
     * @return void
     */
    public function testCollectsAnEnumReachedThroughAShape(): void
    {
        Config::set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class, Organization::class => OrganizationResource::class]);

        $this->router()->get('referencing', [PathResponseSchemaController::class, 'referencing'])->notDocumentedIn('internal'); // @phpstan-ignore method.notFound

        self::assertSame(['public' => [UserStatus::class, VerificationMethod::class], 'internal' => []], $this->collector()->collect());
    }

    /**
     * Test that no enum is collected from a document a version change leaves
     * without component schemas.
     *
     * @return void
     */
    public function testCollectsNoEnumFromADocumentWithoutSchemas(): void
    {
        Config::set('api-toolkit.openapi.audiences', []);
        Config::set('api-toolkit.versioning.enabled', true);
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01', 'retired' => true, 'changes' => [ScriptedChange::class]]]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: static function (VersionedDocument $document): void {
            $document->replace(['paths' => [], 'components' => ['schemas' => []]] + $document->toArray());
        }));

        $this->router()->get('statuses/{status}', static fn (UserStatus $status): string => $status->value);

        self::assertSame(['public' => []], $this->collector()->collect());
    }

    /**
     * Test that the default audience's enums are collected when no audience is
     * configured.
     *
     * @return void
     */
    public function testCollectsTheDefaultAudienceWhenNoneIsConfigured(): void
    {
        Config::set('api-toolkit.openapi.audiences', []);

        $this->router()->get('statuses/{status}', static fn (UserStatus $status): string => $status->value);

        self::assertSame(['public' => [UserStatus::class]], $this->collector()->collect());
    }

    /**
     * Resolve the collector from the container.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector
     */
    private function collector(): ReferencedEnumCollector
    {
        assert($this->app !== null);

        return $this->app->make(ReferencedEnumCollector::class);
    }

    /**
     * Resolve the application router.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
