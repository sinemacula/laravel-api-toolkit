<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi\Billing;

use Tests\Fixtures\OpenApi\PathPlainController;

/**
 * Fixture controller without a #[Tag], in a namespace of its own for the tag
 * namespace map to match, inheriting its actions from another namespace.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class InvoiceController extends PathPlainController {}
