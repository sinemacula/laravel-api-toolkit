<?php

declare(strict_types = 1);

namespace Tests\Unit\Exceptions;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use Tests\TestCase;

/**
 * Tests for the refusal of a request a version change cannot upgrade.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(UpgradeRejectedException::class)]
final class UpgradeRejectedExceptionTest extends TestCase
{
    /**
     * Test that a rename collision is refused at the given path, naming both
     * keys in the request's locale.
     *
     * @return void
     */
    public function testCollisionNamesBothKeysAtThePath(): void
    {
        Lang::addLines(['validation.versioning.rename_collision' => ':key and :other clash.'], 'fr', 'api-toolkit');
        App::setLocale('fr');

        $exception = UpgradeRejectedException::collision('filters.$and.0.name', 'name', 'full_name');

        self::assertSame(['filters.$and.0.name' => ['name and full_name clash.']], $exception->errors());
        self::assertSame(422, $exception->status);
    }
}
