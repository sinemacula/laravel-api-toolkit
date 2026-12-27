<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources\Contracts;

use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;

/**
 * Marks a resource or collection that can queue its batched fields before it
 * renders.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
interface PreparesBatchedFields
{
    /**
     * Queue every batched field below this resource, and keep what it settles
     * for the render.
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation  $preparation
     * @return void
     */
    public function prepareBatchedFields(BatchPreparation $preparation): void;

    /**
     * Drop what was prepared, so the next render prepares afresh.
     *
     * @return void
     */
    public function releaseBatchedFields(): void;
}
