<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

/**
 * Settles an object's properties against the if/then/else conditions of its
 * parts, sending those the branch each condition takes requires and none it
 * sets to the false schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ConditionalBranches
{
    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     */
    public function __construct(

        /** The document the object's schema belongs to. */
        private SchemaDocument $schemas,
    ) {}

    /**
     * Build an object from a set of properties, then rebuild it with those the
     * branches its conditions take require and without those they forbid, in
     * declared order, until the same set is required and built again.
     *
     * @param  list<string>  $set
     * @param  list<string>  $names
     * @param  array<string, array<array-key, mixed>>  $parts
     * @param  \Closure(list<string>, list<string>): (\SineMacula\ApiToolkit\OpenApi\Examples\MissingValue|\stdClass)  $build
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\MissingValue|\stdClass
     */
    public function settle(array $set, array $names, array $parts, \Closure $build): MissingValue|\stdClass
    {
        $state = [$set, []];
        $seen  = [];

        do {
            $seen[] = $state;

            [$current, $demanded] = $state;

            $object = $build($current, $demanded);

            if ($object instanceof MissingValue) {
                return $object;
            }

            [$required, $forbidden] = $this->branches($parts, $object);

            $state = [array_values(array_diff(array_intersect($names, [...$set, ...$required]), $forbidden)), $required];
        } while (!in_array($state, $seen, true));

        return $object;
    }

    /**
     * Resolve the names the branch each condition takes for the value requires,
     * and those it sets to the false schema.
     *
     * @param  array<string, array<array-key, mixed>>  $parts
     * @param  \stdClass  $value
     * @return array{list<string>, list<string>}
     */
    private function branches(array $parts, \stdClass $value): array
    {
        $required  = [];
        $forbidden = [];

        foreach ($parts as $pointer => $part) {

            if (!array_key_exists('if', $part)) {
                continue;
            }

            $taken = $this->schemas->mismatch($value, SchemaDocument::append($pointer, 'if')) === null ? 'then' : 'else';

            /** @var array{required?: list<string>, properties?: array<array-key, mixed>} $branch */
            $branch = $part[$taken] ?? [];

            $required = [...$required, ...$branch['required'] ?? []];

            foreach ($branch['properties'] ?? [] as $name => $property) {

                if ($property !== false) {
                    continue;
                }

                $forbidden[] = (string) $name;
            }
        }

        return [$required, $forbidden];
    }
}
