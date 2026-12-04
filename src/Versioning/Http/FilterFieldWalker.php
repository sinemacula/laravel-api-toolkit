<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Http;

use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Repositories\Criteria\Concerns\FilterApplier;

/**
 * Renames the fields and relations a filter document names, wherever the filter
 * grammar places them.
 *
 * Logical groups are walked through, the relations of $has and $hasnt renamed,
 * and conditions and $scope arguments left as sent. A key whose value is a
 * document of conditions names a field; any other document names a relation.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class FilterFieldWalker
{
    /** @var list<string> The groups whose members are documents at the same level */
    private const array GROUPS = ['$and', '$or'];

    /** @var list<string> The operators whose members name relations */
    private const array EXISTENCE = ['$has', '$hasnt'];

    /**
     * Constructor.
     *
     * @param  \Closure(string, list<string>, bool): string  $rename
     */
    public function __construct(

        /** Maps a name, the relations above it and whether it names a relation, to its new name */
        private \Closure $rename,
    ) {}

    /**
     * Rename the names of the given filter document.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    public function walk(array $document): array
    {
        return $this->document($document, [], 'filters');
    }

    /**
     * Rename the names of one document under the given relations.
     *
     * @param  array<array-key, mixed>  $document
     * @param  list<string>  $relations
     * @param  string  $path
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    private function document(array $document, array $relations, string $path): array
    {
        $names  = $this->names($document, $relations, $path, false);
        $walked = [];

        foreach ($document as $key => $value) {

            if (!isset($names[$key])) {
                $walked[$key] = $this->operator($key, $value, $relations, $path . '.' . $key);
                continue;
            }

            $walked[$names[$key]] = $this->isDocument($value) ? $this->document($value, [...$relations, (string) $key], $path . '.' . $key) : $value;
        }

        return $walked;
    }

    /**
     * Rename the names under one operator of a document.
     *
     * @param  int|string  $operator
     * @param  mixed  $value
     * @param  list<string>  $relations
     * @param  string  $path
     * @return mixed
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    private function operator(int|string $operator, mixed $value, array $relations, string $path): mixed
    {
        if (in_array($operator, self::GROUPS, true) && is_array($value) && array_is_list($value)) {
            return array_map(
                fn (mixed $member, int $index): mixed => is_array($member) ? $this->document($member, $relations, $path . '.' . $index) : $member,
                $value,
                array_keys($value),
            );
        }

        if (in_array($operator, self::EXISTENCE, true) && (is_array($value) || is_string($value))) {
            return $this->existence($value, $relations, $path);
        }

        return $value;
    }

    /**
     * Rename the relations a $has or $hasnt names: a bare name, a list of
     * names, or names mapped to documents.
     *
     * @param  array<array-key, mixed>|string  $value
     * @param  list<string>  $relations
     * @param  string  $path
     * @return array<array-key, mixed>|string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    private function existence(array|string $value, array $relations, string $path): array|string
    {
        if (is_string($value)) {
            return ($this->rename)($value, $relations, true);
        }

        $names  = $this->names($value, $relations, $path, true);
        $walked = [];

        foreach ($value as $key => $member) {

            if (isset($names[$key])) {
                $walked[$names[$key]] = is_array($member) ? $this->document($member, [...$relations, (string) $key], $path . '.' . $key) : $member;
                continue;
            }

            $walked[$key] = is_int($key) && is_string($member) ? ($this->rename)($member, $relations, true) : $member;
        }

        return $walked;
    }

    /**
     * Map each name keying a level to its new name, refusing two that meet.
     *
     * @param  array<array-key, mixed>  $level
     * @param  list<string>  $relations
     * @param  string  $path
     * @param  bool  $relationsOnly
     * @return array<string, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    private function names(array $level, array $relations, string $path, bool $relationsOnly): array
    {
        $names = [];

        foreach ($level as $key => $value) {

            if (!is_string($key) || str_starts_with($key, '$')) {
                continue;
            }

            $name  = ($this->rename)($key, $relations, $relationsOnly || $this->isDocument($value));
            $taken = array_search($name, $names, true);

            if ($taken !== false) {
                throw UpgradeRejectedException::collision($path . '.' . $key, $key, $taken);
            }

            $names[$key] = $name;
        }

        return $names;
    }

    /**
     * Determine whether a value is a document of filters, as a relation takes,
     * rather than a value or a document of conditions.
     *
     * @param  mixed  $value
     * @return bool
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private function isDocument(mixed $value): bool
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }

        foreach (array_keys($value) as $key) {
            if (!is_string($key) || !str_starts_with($key, '$') || in_array($key, FilterApplier::STRUCTURAL_OPERATORS, true)) {
                return true;
            }
        }

        return $value === [];
    }
}
