<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Illuminate\Pagination\Cursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Examples\Body;
use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\Examples\ExamplePager;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;

/**
 * Tests for the pager of a response's page examples.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExamplePager::class)]
final class ExamplePagerTest extends TestCase
{
    /** The URL of the operation every page is drawn for */
    private const string URL = 'https://api.example.com/nodes';

    /** A record keyed by its id */
    private const array RECORD = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']];

    /**
     * Test that each page shape of a collection shows its operation's page on
     * the column given for it, whatever shape comes first, the list beside them
     * keeping its first record.
     *
     * @return void
     */
    public function testPageShapesShowTheOperationsPage(): void
    {
        $records  = [['id' => 3], ['id' => 4]];
        $union    = (new EnvelopeBuilder)->anyCollectionEnvelopeFor(['$ref' => '#/components/schemas/Node']);
        $expected = [
            'LengthAwarePage' => ['summary' => 'Length-aware page', 'value' => [
                'data'  => $records,
                'meta'  => ['total' => 5, 'total_capped' => false, 'count' => 2, 'continue' => true],
                'links' => [
                    'self'  => self::URL . '?limit=2&page=2',
                    'first' => self::URL . '?limit=2&page=1',
                    'prev'  => self::URL . '?limit=2&page=1',
                    'next'  => self::URL . '?limit=2&page=3',
                    'last'  => self::URL . '?limit=2&page=3',
                ],
            ]],
            'CursorPage' => ['summary' => 'Cursor page', 'value' => [
                'data'  => $records,
                'meta'  => ['continue' => true],
                'links' => [
                    'self' => self::URL . '?cursor=' . $this->token(2, true) . '&limit=2',
                    'prev' => self::URL . '?limit=2&cursor=' . $this->token(3, false),
                    'next' => self::URL . '?limit=2&cursor=' . $this->token(4, true),
                ],
            ]],
            'UnpaginatedList' => ['summary' => 'Unpaginated list', 'value' => ['data' => [['id' => 1]]]],
        ];

        self::assertSame($expected, $this->decoded($this->page($union)));
        self::assertSame(array_reverse($expected, true), $this->decoded($this->page(['anyOf' => array_reverse((array) $union['anyOf'])])));
    }

    /**
     * Test that a page keeps its generated value in a request, when it lists
     * its own, when its list cannot hold the page, has no item schema, its
     * records have no value, even where the schema would take the stand-in for
     * one, or its records' keys do not ascend.
     *
     * @return void
     */
    public function testPageIsLeftAsGeneratedWhereItCannotBeShown(): void
    {
        $requested = $this->decoded($this->page((new EnvelopeBuilder)->anyCollectionEnvelopeFor(['$ref' => '#/components/schemas/Node']), ExampleScope::REQUEST));

        self::assertIsArray($requested);
        self::assertSame([[['id' => 1]], [['id' => 1]], [['id' => 1]]], array_column(array_column($requested, 'value'), 'data'));

        $page   = (new EnvelopeBuilder)->cursorCollectionEnvelope('#/components/schemas/Node');
        $fields = (array) $page['properties'];
        $single = ['data' => [['id' => 1]], 'meta' => ['continue' => false], 'links' => ['self' => 'https://example.com/resources', 'prev' => null, 'next' => null]];
        $listed = [...$single, 'meta' => ['continue' => true]];
        $data   = static fn (array $schema): array => [...$page, 'properties' => [...$fields, 'data' => ['type' => 'array', ...$schema]]];
        $node   = ['$ref' => '#/components/schemas/Node'];
        $fixed  = ['$ref' => '#/components/schemas/Fixed'];

        self::assertSame(['default' => ['value' => $single]], $this->decoded($this->page($page, ExampleScope::REQUEST)));
        self::assertSame(['default' => ['value' => $listed]], $this->decoded($this->page([...$page, 'examples' => [$listed]])));
        self::assertSame(['default' => ['value' => $single]], $this->decoded($this->page($data(['items' => $node, 'maxItems' => 1]))));
        self::assertSame(['default' => ['value' => [...$single, 'data' => ['string']]]], $this->decoded($this->page($data([]))));
        self::assertSame(['default' => ['value' => [...$single, 'data' => []]]], $this->decoded($this->page($data(['items' => ['$ref' => '#/components/schemas/Code']]))));
        self::assertSame(['default' => ['value' => [...$single, 'data' => []]]], $this->decoded($this->page($data(['items' => ['$ref' => '#/components/schemas/Pointer']]))));
        self::assertSame(['default' => ['value' => [...$single, 'data' => [['id' => 42]]]]], $this->decoded($this->page($data(['items' => $fixed]))));
    }

    /**
     * Test that a page reads its records through a referenced list, keeping the
     * shape's other properties, as an object.
     *
     * @return void
     */
    public function testPageReadsItsRecordsThroughAReferencedList(): void
    {
        $page     = (new EnvelopeBuilder)->cursorCollectionEnvelope('#/components/schemas/Node');
        $examples = $this->page([
            ...$page,
            'properties' => [...(array) $page['properties'], 'data' => ['$ref' => '#/components/schemas/Nodes'], 'kind' => ['const' => 'nodes']],
            'required'   => [...(array) $page['required'], 'kind'],
        ]);

        self::assertInstanceOf(\stdClass::class, $examples['default']['value']);
        $value = $this->decoded($examples['default']['value']);

        self::assertIsArray($value);
        self::assertSame(['data' => [['id' => 3], ['id' => 4]], 'kind' => 'nodes'], array_intersect_key($value, ['data' => 0, 'kind' => 0]));
    }

    /**
     * Generate the examples of a GET /nodes response body and page them.
     *
     * @param  array<string, mixed>  $schema
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope  $scope
     * @return array<string, array{summary?: string, value: mixed}>
     */
    private function page(array $schema, ExampleScope $scope = ExampleScope::RESPONSE): array
    {
        $keys    = ['paths', '/nodes', 'get', 'responses', 200, 'content', 'application/json'];
        $schemas = SchemaDocument::of([
            'servers'    => [['url' => 'https://api.example.com']],
            'paths'      => ['/nodes' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => $schema]]]]]]],
            'components' => ['schemas' => [
                ...(new EnvelopeBuilder)->buildSchemas(),
                'Node'    => self::RECORD,
                'Nodes'   => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']],
                'Fixed'   => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'examples' => [42]]], 'required' => ['id']],
                'Code'    => ['type' => 'string', 'pattern' => '^x$'],
                'Pointer' => ['type' => 'object', 'properties' => ['pointer' => ['type' => 'string', 'pattern' => '^/components/']], 'required' => ['pointer']],
            ]],
        ]);

        $generator = new ExampleGenerator($schemas);
        $body      = new Body('GET /nodes response 200', $keys, [], $scope);
        $examples  = $generator->generate($body->schemaPointer(), ExampleScope::RESPONSE);

        self::assertIsArray($examples);

        return (new ExamplePager($schemas, $generator, ['/nodes' => ['get' => 'nodes.id']]))->page($body, $examples);
    }

    /**
     * Encode a cursor on a node's key.
     *
     * @param  int  $key
     * @param  bool  $next
     * @return string
     */
    private function token(int $key, bool $next): string
    {
        return (new Cursor(['nodes.id' => $key], $next))->encode();
    }

    /**
     * Decode a value as written.
     *
     * @param  mixed  $value
     * @return mixed
     */
    private function decoded(mixed $value): mixed
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
