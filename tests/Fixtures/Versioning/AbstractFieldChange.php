<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change the container cannot build, being abstract.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class AbstractFieldChange extends VersionChange {}
