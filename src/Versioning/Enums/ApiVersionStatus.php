<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Enums;

/**
 * Defines where a published API version stands in its lifecycle.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum ApiVersionStatus: string
{
    /** Dated after today, so no client can select it yet */
    case STAGED = 'staged';

    /** Selectable and not deprecated */
    case SUPPORTED = 'supported';

    /** Selectable, its deprecation date reached */
    case DEPRECATED = 'deprecated';

    /** No longer served */
    case RETIRED = 'retired';
}
