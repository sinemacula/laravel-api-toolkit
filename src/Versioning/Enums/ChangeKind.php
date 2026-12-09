<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Enums;

/**
 * The kinds of change an API version's notes list.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum ChangeKind: string
{
    /** Something the version adds */
    case NEW = 'new';

    /** Something the version changes compatibly */
    case CHANGED = 'changed';

    /** A defect the version fixes */
    case FIXED = 'fixed';

    /** A change older clients must migrate for */
    case BREAKING = 'breaking';

    /** Something the version deprecates */
    case DEPRECATED = 'deprecated';
}
