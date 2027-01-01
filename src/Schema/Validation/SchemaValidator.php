<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Schema\Validation;

use SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider;
use SineMacula\ApiToolkit\Contracts\SchemaValidationRule;
use SineMacula\ApiToolkit\Exceptions\InvalidSchemaException;
use SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery;
use SineMacula\ApiToolkit\Http\Resources\ResourceTypeIndex;
use SineMacula\ApiToolkit\Schema\RelationTraversal;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;

/**
 * Orchestrates schema validation across all registered resources.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SchemaValidator
{
    /** @var array<int|string, \SineMacula\ApiToolkit\Contracts\SchemaValidationRule> */
    private array $rules;

    /**
     * Create a new schema validator.
     *
     * @param  \SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider  $introspector
     * @param  \SineMacula\ApiToolkit\Contracts\SchemaValidationRule  ...$rules
     */
    public function __construct(

        /** Resolves the relations a filter may descend through */
        private SchemaIntrospectionProvider $introspector,

        // The rules each resource is validated against
        SchemaValidationRule ...$rules,
    ) {
        $this->rules = $rules;
    }

    /**
     * Validate all schemas in the provided resource map and every catalogued
     * resource it does not bind.
     *
     * Declarations the catalogue could not verify do not fail validation.
     *
     * @param  array<class-string, class-string>  $resourceMap
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidSchemaException
     */
    public function validate(array $resourceMap): void
    {
        $report = $this->report($resourceMap);

        if ($report->errors !== []) {
            throw new InvalidSchemaException($report->errors);
        }
    }

    /**
     * Run every rule over the resource map, every additional resource, every
     * resource a filter reaches through them and every catalogued resource left
     * unbound, keeping what could not be verified apart from the defects.
     *
     * A reached resource is validated once per model it serves. An unbound one
     * is validated with no model, so the rules reading the model's table skip
     * it.
     *
     * @param  array<class-string, class-string>  $resourceMap
     * @return \SineMacula\ApiToolkit\Schema\Validation\SchemaValidationReport
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidSchemaException
     */
    public function report(array $resourceMap): SchemaValidationReport
    {
        $traversal = new RelationTraversal($this->introspector, $resourceMap);
        $queue     = $this->registeredPairs($resourceMap);
        $validated = array_map(static fn (array $pair): string => $pair[0], $queue);
        $findings  = [];

        while ($queue !== []) {

            [$resourceClass, $modelClass] = array_shift($queue);

            array_push($findings, ...$this->check($resourceClass, $modelClass));

            foreach ($traversal->edges($resourceClass, $modelClass) as $edge) {

                $pair = $edge->resource . '|' . $edge->model;

                if ($edge->resource === null || isset($validated[$pair])) {
                    continue;
                }

                $queue[]          = [$edge->resource, $edge->model];
                $validated[$pair] = $edge->resource;
            }
        }

        $unbound = array_diff(ResourceTypeIndex::all(), $validated);

        foreach ($unbound as $resourceClass) {
            array_push($findings, ...$this->check($resourceClass, null));
        }

        return new SchemaValidationReport(
            errors: array_values(array_filter($findings, static fn (object $finding): bool => $finding instanceof SchemaValidationError)),
            unverified: array_values(array_filter($findings, static fn (object $finding): bool => $finding instanceof UnverifiedDeclaration)),
            resourceCount: count($validated) + count($unbound),
        );
    }

    /**
     * List each registered resource with each model it presents, once per pair.
     *
     * @param  array<class-string, class-string>  $resourceMap
     * @return array<string, array{class-string, class-string}>
     */
    private function registeredPairs(array $resourceMap): array
    {
        $pairs = [];

        foreach ($resourceMap as $modelClass => $resourceClass) {
            $pairs[$resourceClass . '|' . $modelClass] = [$resourceClass, $modelClass];
        }

        foreach (ResourceDiscovery::additional() as $resourceClass => $modelClasses) {
            foreach ($modelClasses as $modelClass) {
                $pairs[$resourceClass . '|' . $modelClass] = [$resourceClass, $modelClass];
            }
        }

        return $pairs;
    }

    /**
     * Run every rule over one resource.
     *
     * @param  string  $resourceClass
     * @param  string|null  $modelClass
     * @return array<int, \SineMacula\ApiToolkit\Schema\Validation\SchemaValidationError|\SineMacula\ApiToolkit\Schema\Validation\UnverifiedDeclaration>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidSchemaException
     */
    private function check(string $resourceClass, ?string $modelClass): array
    {
        $schema   = SchemaCompiler::compile($resourceClass);
        $findings = [];

        foreach ($this->rules as $rule) {
            array_push($findings, ...$rule->validate($resourceClass, $modelClass, $schema));
        }

        return $findings;
    }
}
