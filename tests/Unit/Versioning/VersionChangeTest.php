<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Enums\ChangeKind;
use SineMacula\ApiToolkit\Versioning\Http\VersionedError;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\ApiToolkit\Versioning\VersionChange;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\RenameUserName;

/**
 * Tests for the base of a version change.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionChange::class)]
final class VersionChangeTest extends TestCase
{
    /**
     * Test that a change is a breaking change with neither description nor
     * migration unless it says otherwise.
     *
     * @return void
     */
    public function testChangeIsABreakingNoteByDefault(): void
    {
        $change = new RenameUserName;

        self::assertSame(ChangeKind::BREAKING, $change->kind());
        self::assertNull($change->description());
        self::assertNull($change->migration());
    }

    /**
     * Test that a change's note names, once each, the operations its
     * operations() and removesOperations() name, but not every operation.
     *
     * @return void
     */
    public function testChangeListsTheOperationsItNamesAsItsEndpoints(): void
    {
        $change = new class extends VersionChange {
            /**
             * Summarise the change in one line.
             *
             * @return string
             */
            #[\Override]
            public function title(): string
            {
                return 'Reports move.';
            }

            /**
             * List the operations the change reshapes.
             *
             * @return list<string>
             */
            #[\Override]
            public function operations(): array
            {
                return ['reports.index', self::EVERY_OPERATION, 'reports.show'];
            }

            /**
             * List the operations the change removes.
             *
             * @return list<string>
             */
            #[\Override]
            public function removesOperations(): array
            {
                return ['reports.show', 'reports.legacy'];
            }
        };

        self::assertSame(['reports.index', 'reports.show', 'reports.legacy'], $change->endpoints());
        self::assertSame([], (new RenameUserName)->endpoints());
    }

    /**
     * Test that a change removes no operation unless it lists one.
     *
     * @return void
     */
    public function testChangeRemovesNoOperationByDefault(): void
    {
        self::assertSame([], (new RenameUserName)->removesOperations());
    }

    /**
     * Test that a change upgrades no operation unless it lists one, and leaves
     * a request it does not override the upgrade of as sent.
     *
     * @return void
     */
    public function testChangeUpgradesNothingByDefault(): void
    {
        $request = Request::create('/users?order=name', 'POST', ['name' => 'Ada']);

        (new RenameUserName)->upgradeRequest(new VersionedRequest($request));

        self::assertSame([], (new RenameUserName)->operations());
        self::assertSame(['name' => 'Ada'], $request->request->all());
        self::assertSame(['order' => 'name'], $request->query->all());
    }

    /**
     * Test that a change lists no resource and downgrades nothing unless it
     * overrides a hook.
     *
     * @return void
     */
    public function testChangeDowngradesNothingByDefault(): void
    {
        $change   = new RenameUserName;
        $node     = ResourceNode::make(UserResource::class, ['name' => 'Ada']);
        $response = new VersionedResponse(new JsonResponse([], 422), ['error' => ['status' => 422]]);

        $change->downgradeResource($node);
        $change->downgradeResponse($response);
        $change->downgradeError(new VersionedError($response));

        self::assertSame([], $change->schemas());
        self::assertSame(['name' => 'Ada'], $node->fields());
        self::assertSame(['error' => ['status' => 422]], $response->body());
        self::assertSame(422, $response->status());
    }

    /**
     * Test that a change leaves a document as it is unless it overrides the
     * document hook.
     *
     * @return void
     */
    public function testChangeDocumentsNothingByDefault(): void
    {
        $document = new VersionedDocument(['paths' => ['/users' => ['get' => ['tags' => ['User']]]]], []);

        (new RenameUserName)->downgradeOpenApi($document);

        self::assertSame(['paths' => ['/users' => ['get' => ['tags' => ['User']]]]], $document->toArray());
    }
}
