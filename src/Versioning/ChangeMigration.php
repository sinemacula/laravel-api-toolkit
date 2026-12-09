<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

/**
 * How a call looked before a change and looks after it, each as Markdown.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ChangeMigration
{
    /**
     * Constructor.
     *
     * @param  string  $before
     * @param  string  $after
     */
    public function __construct(

        /** The call before the change */
        public string $before,

        /** The call after the change */
        public string $after,
    ) {}
}
