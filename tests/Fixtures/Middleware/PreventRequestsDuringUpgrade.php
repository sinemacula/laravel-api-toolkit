<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;

/**
 * An application's own maintenance middleware, extending Laravel's.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PreventRequestsDuringUpgrade extends PreventRequestsDuringMaintenance {}
