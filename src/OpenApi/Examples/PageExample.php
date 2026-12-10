<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use Illuminate\Pagination\Cursor;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The page an operation's examples show: the second page of five records at two
 * a page, or fewer when the operation allows fewer, with the meta and links the
 * API sends for it.
 *
 * Its records are the one before the page, which the cursor reaching the page
 * points from, then those on it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class PageExample
{
    /** The records the page's query matches */
    private const int TOTAL = 5;

    /** The page size asked for, where the operation allows it */
    private const int SIZE = 2;

    /** @var int The records on the page. */
    private int $size;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\PageTarget  $target
     */
    public function __construct(

        /** The operation the page is drawn for. */
        private PageTarget $target,
    ) {
        $this->size = min(self::SIZE, $target->limit ?? self::SIZE);
    }

    /**
     * List the ordinal of each record, from zero for the first record matched.
     *
     * @return list<int>
     */
    public function ordinals(): array
    {
        return range($this->size - 1, 2 * $this->size - 1);
    }

    /**
     * Determine whether the records' keys ascend, as the API orders them.
     *
     * @param  list<mixed>  $records
     * @return bool
     */
    public function ascends(array $records): bool
    {
        $keys = array_map($this->key(...), $records, $this->ordinals());

        foreach (array_slice($keys, 1) as $index => $key) {
            if ($key <= $keys[$index]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build the data, meta and links of the length-aware page holding the
     * records.
     *
     * @param  list<mixed>  $records
     * @return array{data: list<mixed>, meta: array<string, bool|int>, links: array<string, string>}
     */
    public function lengthAware(array $records): array
    {
        return [
            'data'  => array_slice($records, 1),
            'meta'  => ['total' => self::TOTAL, 'total_capped' => false, 'count' => $this->size, 'continue' => true],
            'links' => [
                'self'  => $this->url(['limit' => $this->size, 'page' => 2]),
                'first' => $this->url(['limit' => $this->size, 'page' => 1]),
                'prev'  => $this->url(['limit' => $this->size, 'page' => 1]),
                'next'  => $this->url(['limit' => $this->size, 'page' => 3]),
                'last'  => $this->url(['limit' => $this->size, 'page' => intdiv(self::TOTAL - 1, $this->size) + 1]),
            ],
        ];
    }

    /**
     * Build the data, meta and links of the cursor page holding the records,
     * reached by the cursor after the record before it.
     *
     * The request's own link lists its query sorted, the others put the cursor
     * after the query they carry over, as the API does.
     *
     * @param  list<mixed>  $records
     * @return array{data: list<mixed>, meta: array<string, bool>, links: array<string, string>}
     */
    public function cursor(array $records): array
    {
        $keys = array_map($this->key(...), $records, $this->ordinals());

        return [
            'data'  => array_slice($records, 1),
            'meta'  => ['continue' => true],
            'links' => [
                'self' => $this->url(['cursor' => $this->token($keys[0], true), 'limit' => $this->size]),
                'prev' => $this->url(['limit' => $this->size, 'cursor' => $this->token($keys[1], false)]),
                'next' => $this->url(['limit' => $this->size, 'cursor' => $this->token($keys[$this->size], true)]),
            ],
        ];
    }

    /**
     * Read the value a record holds for the cursor's column, else number the
     * record.
     *
     * @param  mixed  $record
     * @param  int  $ordinal
     * @return mixed
     */
    private function key(mixed $record, int $ordinal): mixed
    {
        $attribute = Str::afterLast($this->target->column, '.');

        return $record instanceof \stdClass && property_exists($record, $attribute) ? $record->{$attribute} : $ordinal + 1;
    }

    /**
     * Encode the cursor pointing from a record's key, as the API issues it.
     *
     * @param  mixed  $key
     * @param  bool  $next
     * @return string
     */
    private function token(mixed $key, bool $next): string
    {
        return (new Cursor([$this->target->column => $key], $next))->encode();
    }

    /**
     * Build the operation's URL with a query.
     *
     * @param  array<string, int|string>  $query
     * @return string
     */
    private function url(array $query): string
    {
        return $this->target->url . '?' . Arr::query($query);
    }
}
