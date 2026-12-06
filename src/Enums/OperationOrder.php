<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Enums;

/**
 * Defines the order of the exported paths and their operations.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
enum OperationOrder: string
{
    /** Paths and operations follow the route order */
    case REGISTRATION = 'registration';

    /** Paths nest under the resource they belong to, operations by method */
    case RESOURCE = 'resource';
}
