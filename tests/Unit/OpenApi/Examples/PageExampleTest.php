<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Illuminate\Pagination\Cursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\PageExample;
use SineMacula\ApiToolkit\OpenApi\Examples\PageTarget;

/**
 * Tests for the page an operation's examples show.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PageExample::class)]
final class PageExampleTest extends TestCase
{
    /** The URL of the operation every page is drawn for */
    private const string URL = 'https://api.example.com/users';

    /**
     * Test that the length-aware page is the second page of five records at two
     * a page, holding the records after the one before it.
     *
     * @return void
     */
    public function testLengthAwarePageIsTheSecondOfFiveAtTwoAPage(): void
    {
        $page = new PageExample(new PageTarget(self::URL, 'users.id', 100));

        self::assertSame([1, 2, 3], $page->ordinals());
        self::assertSame([
            'data'  => ['record 3', 'record 4'],
            'meta'  => ['total' => 5, 'total_capped' => false, 'count' => 2, 'continue' => true],
            'links' => [
                'self'  => self::URL . '?limit=2&page=2',
                'first' => self::URL . '?limit=2&page=1',
                'prev'  => self::URL . '?limit=2&page=1',
                'next'  => self::URL . '?limit=2&page=3',
                'last'  => self::URL . '?limit=2&page=3',
            ],
        ], $page->lengthAware(['record 2', 'record 3', 'record 4']));
    }

    /**
     * Test that the cursor page is reached from the record before it, its own
     * link listing its query sorted and the others putting the cursor after the
     * limit, each cursor encoded as the API issues it on the records' keys.
     *
     * @return void
     */
    public function testCursorPageLinksEncodeTheRecordsKeys(): void
    {
        $records = [(object) ['id' => 12], (object) ['id' => 13], (object) ['id' => 14]];
        $page    = (new PageExample(new PageTarget(self::URL, 'users.id')))->cursor($records);

        self::assertSame(array_slice($records, 1), $page['data']);
        self::assertSame(['continue' => true], $page['meta']);
        self::assertSame([
            'self' => self::URL . '?cursor=' . $this->token(12, true) . '&limit=2',
            'prev' => self::URL . '?limit=2&cursor=' . $this->token(13, false),
            'next' => self::URL . '?limit=2&cursor=' . $this->token(14, true),
        ], $page['links']);
        self::assertSame(['users.id' => 12, '_pointsToNextItems' => true], $this->decode($page['links']['self']));
        self::assertSame(['users.id' => 13, '_pointsToNextItems' => false], $this->decode($page['links']['prev']));
    }

    /**
     * Test that a record not holding the cursor's column, or not an object, is
     * keyed by its number.
     *
     * @return void
     */
    public function testRecordWithoutItsKeyIsKeyedByItsNumber(): void
    {
        $page = (new PageExample(new PageTarget(self::URL)))->cursor([(object) ['name' => 'Ada'], 7, (object) ['id' => null]]);

        self::assertSame(['id' => 2, '_pointsToNextItems' => true], $this->decode($page['links']['self']));
        self::assertSame(['id' => 3, '_pointsToNextItems' => false], $this->decode($page['links']['prev']));
        self::assertSame(['id' => null, '_pointsToNextItems' => true], $this->decode($page['links']['next']));
    }

    /**
     * Test that records ascend only while each key is above the one before it,
     * a record without its key counting by its number.
     *
     * @return void
     */
    public function testRecordsAscendOnlyByStrictlyRisingKeys(): void
    {
        $page = new PageExample(new PageTarget(self::URL, 'users.id'));

        self::assertTrue($page->ascends([(object) ['id' => 'a'], (object) ['id' => 'b'], (object) ['id' => 'c']]));
        self::assertTrue($page->ascends([(object) ['name' => 'Ada'], 7, (object) ['id' => 4]]));
        self::assertFalse($page->ascends([(object) ['id' => 1], (object) ['id' => 2], (object) ['id' => 2]]));
        self::assertFalse($page->ascends([(object) ['id' => 2], (object) ['id' => 1], (object) ['id' => 3]]));
    }

    /**
     * Test that a limit of one gives the second record alone, reached from the
     * first, of five pages.
     *
     * @return void
     */
    public function testLimitOfOneShowsTheSecondRecordAlone(): void
    {
        $page = new PageExample(new PageTarget(self::URL, 'users.id', 1));

        self::assertSame([0, 1], $page->ordinals());

        $lengthAware = $page->lengthAware([(object) ['id' => 1], (object) ['id' => 2]]);
        $cursor      = $page->cursor([(object) ['id' => 1], (object) ['id' => 2]]);

        self::assertEquals([(object) ['id' => 2]], $lengthAware['data']);
        self::assertSame(1, $lengthAware['meta']['count']);
        self::assertSame(self::URL . '?limit=1&page=3', $lengthAware['links']['next']);
        self::assertSame(self::URL . '?limit=1&page=5', $lengthAware['links']['last']);
        self::assertSame([
            'self' => self::URL . '?cursor=' . $this->token(1, true) . '&limit=1',
            'prev' => self::URL . '?limit=1&cursor=' . $this->token(2, false),
            'next' => self::URL . '?limit=1&cursor=' . $this->token(2, true),
        ], $cursor['links']);
    }

    /**
     * Encode a cursor on a users key.
     *
     * @param  int  $key
     * @param  bool  $next
     * @return string
     */
    private function token(int $key, bool $next): string
    {
        return (new Cursor(['users.id' => $key], $next))->encode();
    }

    /**
     * Decode the cursor a link carries.
     *
     * @param  string  $link
     * @return array<string, mixed>|null
     */
    private function decode(string $link): ?array
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return Cursor::fromEncoded(is_string($query['cursor'] ?? null) ? $query['cursor'] : null)?->toArray();
    }
}
