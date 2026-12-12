<?php

declare(strict_types = 1);

namespace Tests\Concerns;

use SineMacula\ApiToolkit\OpenApi\Metadata\ApiExceptionDiscoverer;

/**
 * Catalogues the fixture exceptions as an application's own would be.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
trait CataloguesFixtureExceptions
{
    /**
     * Bind a discoverer scanning the OpenAPI fixture namespace.
     *
     * @return void
     */
    protected function catalogueFixtureExceptions(): void
    {
        app()->instance(ApiExceptionDiscoverer::class, new ApiExceptionDiscoverer([
            'Tests\Fixtures\OpenApi\\' => [dirname(__DIR__) . '/Fixtures/OpenApi'],
        ]));
    }
}
