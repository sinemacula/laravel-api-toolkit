<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

/**
 * One breaking change, listed under the API version that introduces it.
 *
 * The application implements the newest version; a change keeps the older
 * versions working.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    abstract public function description(): string;

    /**
     * List the operations, by route name or Controller@action, that the version
     * introducing the change and every newer one no longer serve.
     *
     * @return list<string>
     */
    public function removesOperations(): array
    {
        return [];
    }
}
