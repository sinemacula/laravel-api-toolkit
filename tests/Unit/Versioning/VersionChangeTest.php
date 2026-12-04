<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\VersionChange;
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
}
