<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Listeners;

use Illuminate\Http\Request;
use Illuminate\Routing\Events\ResponsePrepared;
use SineMacula\ApiToolkit\Versioning\Downgrader;

/**
 * Downgrades a resource response to the request's API version once the router
 * has prepared it, after the action has set its status and headers and before
 * route middleware reads it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ApplyVersionDowngrades
{
    /**
     * Handle the event.
     *
     * @param  \Illuminate\Routing\Events\ResponsePrepared  $event
     * @return void
     */
    public function handle(ResponsePrepared $event): void
    {
        $request = $event->request;

        if (!$request instanceof Request) {
            return;
        }

        Downgrader::of($request)?->settle($request, $event->response);
    }
}
