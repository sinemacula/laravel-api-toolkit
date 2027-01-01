<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use Tests\TestCase;

/**
 * Tests for the EnvelopeBuilder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(EnvelopeBuilder::class)]
final class EnvelopeBuilderTest extends TestCase
{
    /**
     * Test the length-aware pagination meta schema shape.
     *
     * @return void
     */
    public function testPaginationMetaShape(): void
    {
        $schema = (new EnvelopeBuilder)->buildSchemas()[EnvelopeBuilder::PAGINATION_META_SCHEMA_NAME];

        self::assertSame([
            'title'      => 'Pagination Meta',
            'type'       => 'object',
            'properties' => [
                'total' => [
                    'type'        => 'integer',
                    'description' => 'The records the query matches, or only those offset pagination can reach when the total is capped.',
                ],
                'total_capped' => [
                    'type'        => 'boolean',
                    'description' => 'Whether more records match than the total reports; read past it with cursor pagination.',
                ],
                'count'    => ['type' => 'integer'],
                'continue' => ['type' => 'boolean'],
            ],
            'required' => ['total', 'total_capped', 'count', 'continue'],
            'examples' => [['total' => 1, 'total_capped' => false, 'count' => 1, 'continue' => false]],
        ], $schema);
    }

    /**
     * Test the length-aware pagination links schema shape.
     *
     * @return void
     */
    public function testPaginationLinksShape(): void
    {
        $schema = (new EnvelopeBuilder)->buildSchemas()[EnvelopeBuilder::PAGINATION_LINKS_SCHEMA_NAME];

        self::assertSame([
            'title'      => 'Pagination Links',
            'type'       => 'object',
            'properties' => [
                'self'  => ['type' => 'string', 'format' => 'uri'],
                'first' => ['type' => 'string', 'format' => 'uri'],
                'prev'  => $this->nullableUri(),
                'next'  => $this->nullableUri(),
                'last'  => ['type' => 'string', 'format' => 'uri'],
            ],
            'required' => ['self', 'first', 'prev', 'next', 'last'],
            'examples' => [[
                'self'  => 'https://example.com/resources?page=1',
                'first' => 'https://example.com/resources?page=1',
                'prev'  => null,
                'next'  => null,
                'last'  => 'https://example.com/resources?page=1',
            ]],
        ], $schema);
    }

    /**
     * Test that the entity-tag header references a built header component.
     *
     * @return void
     */
    public function testEntityTagHeadersReferenceTheirComponent(): void
    {
        $builder = new EnvelopeBuilder;

        self::assertSame(['ETag' => ['$ref' => '#/components/headers/ETag']], $builder->entityTagHeaders());
        self::assertArrayHasKey('ETag', $builder->buildHeaders());
    }

    /**
     * Test that the cursor pagination meta carries only the continue flag.
     *
     * @return void
     */
    public function testCursorPaginationMetaShape(): void
    {
        $schema = (new EnvelopeBuilder)->buildSchemas()[EnvelopeBuilder::CURSOR_PAGINATION_META_SCHEMA_NAME];

        self::assertSame([
            'title'      => 'Cursor Pagination Meta',
            'type'       => 'object',
            'properties' => [
                'continue' => ['type' => 'boolean'],
            ],
            'required' => ['continue'],
            'examples' => [['continue' => false]],
        ], $schema);
    }

    /**
     * Test the cursor pagination links schema shape.
     *
     * @return void
     */
    public function testCursorPaginationLinksShape(): void
    {
        $schema = (new EnvelopeBuilder)->buildSchemas()[EnvelopeBuilder::CURSOR_PAGINATION_LINKS_SCHEMA_NAME];

        self::assertSame([
            'title'      => 'Cursor Pagination Links',
            'type'       => 'object',
            'properties' => [
                'self' => ['type' => 'string', 'format' => 'uri'],
                'prev' => $this->nullableUri(),
                'next' => $this->nullableUri(),
            ],
            'required' => ['self', 'prev', 'next'],
            'examples' => [['self' => 'https://example.com/resources', 'prev' => null, 'next' => null]],
        ], $schema);
    }

    /**
     * Test that nullable links use a 2020-12 null type union member.
     *
     * @return void
     */
    public function testNullableLinksUseTheNullUnionMember(): void
    {
        $prev = (new EnvelopeBuilder)->buildSchemas()[EnvelopeBuilder::PAGINATION_LINKS_SCHEMA_NAME]['properties']['prev'];

        self::assertSame(['type' => 'string', 'format' => 'uri'], $prev['oneOf'][0]);
        self::assertSame(['type' => 'null'], $prev['oneOf'][1]);
        self::assertIsArray($prev);
        self::assertArrayNotHasKey('nullable', $prev);
    }

    /**
     * Test that the total-count header carries a non-negative integer schema.
     *
     * @return void
     */
    public function testTotalCountHeaderShape(): void
    {
        $header = (new EnvelopeBuilder)->buildHeaders()[EnvelopeBuilder::TOTAL_COUNT_HEADER_NAME];

        self::assertSame('The total number of records across all pages of the length-aware collection, absent when the total is capped.', $header['description']);
        self::assertSame(['type' => 'integer', 'minimum' => 0], $header['schema']);
    }

    /**
     * Test that the entity-tag header carries a described string schema.
     *
     * @return void
     */
    public function testEntityTagHeaderShape(): void
    {
        self::assertSame([
            'description' => 'The weak entity tag of the stored resource, to send in If-Match on a write that must not overwrite a newer state.',
            'schema'      => ['type' => 'string'],
        ], (new EnvelopeBuilder)->buildHeaders()[EnvelopeBuilder::ETAG_HEADER_NAME]);
    }

    /**
     * Test that the single envelope wraps the reference in a data property.
     *
     * @return void
     */
    public function testSingleEnvelopeWrapsTheReference(): void
    {
        $envelope = (new EnvelopeBuilder)->singleEnvelope('#/components/schemas/User');

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'data' => ['$ref' => '#/components/schemas/User'],
            ],
            'required' => ['data'],
        ], $envelope);
    }

    /**
     * Test that the undocumented envelope marks its body as x-undocumented.
     *
     * @return void
     */
    public function testUndocumentedEnvelopeWrapsAnUndocumentedBody(): void
    {
        $envelope = (new EnvelopeBuilder)->undocumentedEnvelope();

        self::assertSame([
            'type'       => 'object',
            'properties' => [
                'data' => ['x-undocumented' => true],
            ],
            'required' => ['data'],
        ], $envelope);
    }

    /**
     * Test that the collection envelope carries length-aware meta and links.
     *
     * @return void
     */
    public function testCollectionEnvelopeWrapsAnArrayWithPaginationComponents(): void
    {
        $envelope = (new EnvelopeBuilder)->collectionEnvelope('#/components/schemas/User');

        self::assertSame([
            'title'      => 'Length-aware page',
            'type'       => 'object',
            'properties' => [
                'data'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/User']],
                'meta'  => ['$ref' => '#/components/schemas/PaginationMeta'],
                'links' => ['$ref' => '#/components/schemas/PaginationLinks'],
            ],
            'required' => ['data', 'meta', 'links'],
        ], $envelope);
    }

    /**
     * Test that the collection envelope wraps any item schema.
     *
     * @return void
     */
    public function testCollectionEnvelopeWrapsAnyItemSchema(): void
    {
        $items    = ['oneOf' => [['$ref' => '#/components/schemas/A'], ['$ref' => '#/components/schemas/B']]];
        $envelope = (new EnvelopeBuilder)->anyCollectionEnvelopeFor($items)['anyOf'][0];

        self::assertSame('Length-aware page', $envelope['title']);
        self::assertSame(['type' => 'array', 'items' => $items], $envelope['properties']['data']);
    }

    /**
     * Test that the cursor collection envelope carries cursor meta and links.
     *
     * @return void
     */
    public function testCursorCollectionEnvelopeReferencesCursorComponents(): void
    {
        $envelope = (new EnvelopeBuilder)->cursorCollectionEnvelope('#/components/schemas/User');

        self::assertSame([
            'title'      => 'Cursor page',
            'type'       => 'object',
            'properties' => [
                'data'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/User']],
                'meta'  => ['$ref' => '#/components/schemas/CursorPaginationMeta'],
                'links' => ['$ref' => '#/components/schemas/CursorPaginationLinks'],
            ],
            'required' => ['data', 'meta', 'links'],
        ], $envelope);
    }

    /**
     * Test that a collection's headers reference the shared total-count header.
     *
     * @return void
     */
    public function testCollectionHeadersReferenceTheTotalCountHeader(): void
    {
        self::assertSame(
            ['Total-Count' => ['$ref' => '#/components/headers/Total-Count']],
            (new EnvelopeBuilder)->collectionHeaders(),
        );
    }

    /**
     * Test that the envelope of a collection of any pagination offers the
     * length-aware page, the cursor page and the unpaginated list.
     *
     * @return void
     */
    public function testAnyCollectionEnvelopeOffersEveryPaginationAndTheList(): void
    {
        $builder = new EnvelopeBuilder;
        $items   = ['$ref' => '#/components/schemas/User'];

        self::assertSame([
            'anyOf' => [
                $builder->collectionEnvelope('#/components/schemas/User'),
                $builder->cursorCollectionEnvelope('#/components/schemas/User'),
                [
                    'title'      => 'Unpaginated list',
                    'type'       => 'object',
                    'properties' => [
                        'data' => ['type' => 'array', 'items' => $items],
                    ],
                    'required' => ['data'],
                ],
            ],
        ], $builder->anyCollectionEnvelopeFor($items));
    }

    /**
     * The expected nullable uri-formatted string schema fragment.
     *
     * @return array<string, mixed>
     */
    private function nullableUri(): array
    {
        return [
            'oneOf' => [
                ['type' => 'string', 'format' => 'uri'],
                ['type' => 'null'],
            ],
        ];
    }
}
