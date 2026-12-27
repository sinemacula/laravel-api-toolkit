<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchPreparation;

/**
 * Resource collection for heterogeneous feeds of polymorphic resources.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PolymorphicCollection extends ToolkitCollection
{
    /**
     * Transform the resource collection into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<int|string, array<array-key, mixed>>
     */
    #[\Override]
    public function toArray(Request $request): array
    {
        /** @var array<int|string, \SineMacula\ApiToolkit\Http\Resources\PolymorphicResource> $items */
        $items = collect($this->collection)->all();

        return BatchPreparation::resolve($items, $request);
    }
}
