<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Support;

/**
 * Lists the models of each resource in a resource map.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ResourceModels
{
    /**
     * Invert a model to resource map into the models of each resource.
     *
     * @param  array<string, string>  $resourceMap
     * @return array<string, list<string>>
     */
    public static function of(array $resourceMap): array
    {
        $models = [];

        foreach ($resourceMap as $model => $resource) {
            $models[$resource][] = $model;
        }

        return $models;
    }
}
