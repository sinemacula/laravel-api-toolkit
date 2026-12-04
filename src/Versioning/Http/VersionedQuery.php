<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Http;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;

/**
 * The query parameters of a request being upgraded, read and written in the
 * shapes the query parser reads them.
 *
 * A parameter the parser would refuse as malformed reads as absent and is left
 * as sent, so the parser still refuses it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class VersionedQuery
{
    /**
     * Constructor.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function __construct(

        /** The request whose query parameters are read and written */
        private Request $request,
    ) {}

    /**
     * Return the fields requested for the given resource type, if any.
     *
     * @param  string  $type
     * @return list<string>|null
     */
    public function fields(string $type): ?array
    {
        return $this->listed('fields', $type);
    }

    /**
     * Request the given fields for the given resource type.
     *
     * @param  string  $type
     * @param  list<string>  $fields
     * @return void
     */
    public function setFields(string $type, array $fields): void
    {
        $this->list('fields', $type, $fields);
    }

    /**
     * Return the aggregates requested for the given resource type, if any.
     *
     * @param  string  $type
     * @return list<string>|null
     */
    public function aggregates(string $type): ?array
    {
        return $this->listed('aggregates', $type);
    }

    /**
     * Request the given aggregates for the given resource type.
     *
     * @param  string  $type
     * @param  list<string>  $aggregates
     * @return void
     */
    public function setAggregates(string $type, array $aggregates): void
    {
        $this->list('aggregates', $type, $aggregates);
    }

    /**
     * Return the requested order, each key mapped to its direction as sent.
     *
     * An order naming a key twice reads as absent.
     *
     * @return array<array-key, string>|null
     */
    public function order(): ?array
    {
        $order = $this->request->query->all()['order'] ?? null;

        if (!is_string($order)) {
            return null;
        }

        $keys = [];

        foreach (explode(',', $order) as $entry) {

            [$key, $direction] = array_pad(array_map(trim(...), explode(':', $entry, 2)), 2, 'asc');

            if ($key === '') {
                continue;
            }

            if (array_key_exists($key, $keys)) {
                return null;
            }

            $keys[$key] = $direction;
        }

        return $keys;
    }

    /**
     * Request the given order, each key mapped to its direction.
     *
     * @param  array<array-key, string>  $order
     * @return void
     */
    public function setOrder(array $order): void
    {
        $entries = array_map(static fn (int|string $key, string $direction): string => $key . ':' . $direction, array_keys($order), $order);

        $this->request->query->set('order', implode(',', $entries));
    }

    /**
     * Rename a key of the requested order, refusing a rename onto a key the
     * order already names.
     *
     * @param  string  $from
     * @param  string  $to
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    public function renameOrder(string $from, string $to): void
    {
        $order = $this->order();

        if ($order === null || !array_key_exists($from, $order)) {
            return;
        }

        if (array_key_exists($to, $order)) {
            throw UpgradeRejectedException::collision('order.' . $to, $to, $from);
        }

        $keys = array_map(static fn (int|string $key): int|string => (string) $key === $from ? $to : $key, array_keys($order));

        $this->setOrder(array_combine($keys, $order));
    }

    /**
     * Return the decoded filter document, if one is sent.
     *
     * @return array<array-key, mixed>|null
     */
    public function filters(): ?array
    {
        $filters = $this->request->query->all()['filters'] ?? null;
        $decoded = is_string($filters) ? json_decode($filters, true) : null;

        return is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : null;
    }

    /**
     * Send the given filter document.
     *
     * @param  array<array-key, mixed>  $filters
     * @return void
     *
     * @throws \JsonException
     */
    public function setFilters(array $filters): void
    {
        $this->request->query->set('filters', json_encode($filters, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /**
     * Rename the fields and relations the filter document names.
     *
     * The callback receives each name, the relations above it as the request
     * names them, and whether it names a relation, and returns its new name.
     * Renaming two keys of one level onto the same name is refused.
     *
     * @param  \Closure(string, list<string>, bool): string  $rename
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     */
    public function mapFilterFields(\Closure $rename): void
    {
        $filters = $this->filters();

        if ($filters === null) {
            return;
        }

        $walked = (new FilterFieldWalker($rename))->walk($filters);

        if ($walked === $filters) {
            return;
        }

        $encoded = json_encode($walked, JSON_PRESERVE_ZERO_FRACTION);

        // A non-finite number cannot be encoded; the parser refuses it as sent
        if ($encoded === false) {
            return;
        }

        $this->request->query->set('filters', $encoded);
    }

    /**
     * Return the comma-separated names a parameter lists for a resource type.
     *
     * @param  string  $parameter
     * @param  string  $type
     * @return list<string>|null
     */
    private function listed(string $parameter, string $type): ?array
    {
        $names = $this->request->query->all()[$parameter][$type] ?? null;

        return is_string($names) ? array_map(trim(...), explode(',', $names)) : null;
    }

    /**
     * List the given names under a parameter for a resource type.
     *
     * @param  string  $parameter
     * @param  string  $type
     * @param  list<string>  $names
     * @return void
     */
    private function list(string $parameter, string $type, array $names): void
    {
        $listed = $this->request->query->all()[$parameter] ?? [];

        $this->request->query->set($parameter, [...is_array($listed) ? $listed : [], $type => implode(',', $names)]);
    }
}
