<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Enums;

use SineMacula\ApiToolkit\OpenApi\Attributes\Description;

/**
 * Fixture string-backed enum whose numeric values describe every case.
 *
 * Proves the case descriptions export as an object keyed by value, not as a
 * list.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum DescribedCode: string
{
    #[Description('The request was refused.')]
    case REFUSED = '0';

    #[Description('The request was accepted.')]
    case ACCEPTED = '1';
}
