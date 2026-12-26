<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources\Batching;

use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\CompiledFieldDefinition;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;

/**
 * Determines whether a resource renders a batched field at any depth of its
 * relations.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @managed-static
 *
 * @internal
 */
final class BatchReach
{
    /** @var array<string, bool> Answers, keyed by resource class */
    private static array $cache = [];

    /**
     * Determine whether the resource, or any it renders through a relation,
     * declares a batched field.
     *
     * @param  string  $resourceClass
     * @return bool
     */
    public static function reaches(string $resourceClass): bool
    {
        return self::$cache[$resourceClass] ??= self::hasBatchedField($resourceClass);
    }

    /**
     * Determine whether the field renders a child that reaches a batched field.
     *
     * @param  \SineMacula\ApiToolkit\Schema\CompiledFieldDefinition  $field
     * @return bool
     */
    public static function isReachedThrough(CompiledFieldDefinition $field): bool
    {
        $child = self::child($field);

        return $child !== null && self::reaches($child);
    }

    /**
     * Clear the memoised answers.
     *
     * They live for the worker, as compiled schemas do; this is for test
     * isolation.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * Determine whether any resource reachable through relations declares a
     * batched field, visiting each once.
     *
     * @param  string  $resourceClass
     * @return bool
     */
    private static function hasBatchedField(string $resourceClass): bool
    {
        $queue = [$resourceClass];
        $seen  = [];

        while (($class = array_pop($queue)) !== null) {

            if (isset($seen[$class]) || !is_subclass_of($class, ApiResource::class)) {
                continue;
            }

            $seen[$class] = true;

            foreach (SchemaCompiler::compile($class)->getFields() as $field) {

                if ($field->batch !== null) {
                    return true;
                }

                $queue[] = self::child($field) ?? $class;
            }
        }

        return false;
    }

    /**
     * Return the resource a relation field renders, or null for any other
     * field.
     *
     * @param  \SineMacula\ApiToolkit\Schema\CompiledFieldDefinition  $field
     * @return string|null
     */
    private static function child(CompiledFieldDefinition $field): ?string
    {
        return $field->relation !== null && $field->accessor === null ? $field->resource : null;
    }
}
