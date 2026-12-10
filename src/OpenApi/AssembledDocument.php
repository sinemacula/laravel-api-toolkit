<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi;

/**
 * Immutable result of assembling an audience's document, with what its routes
 * tell its examples.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class AssembledDocument
{
    /**
     * Constructor.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, array<string, string>>  $cursorColumns
     */
    public function __construct(

        /** The assembled OpenAPI 3.1 document */
        public array $document,

        /** The qualified key column of each operation's resource model, by path and verb */
        public array $cursorColumns,
    ) {}
}
