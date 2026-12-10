<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\Examples\PageTarget;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;

/**
 * Tests for the operation a page example is drawn for.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PageTarget::class)]
final class PageTargetTest extends TestCase
{
    /**
     * Provide the servers of a document, its path item and its operation, and
     * the URL the operation resolves to.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function serverProvider(): iterable
    {
        $document  = [['url' => 'https://api.example.com']];
        $item      = [['url' => 'https://items.example.com']];
        $operation = [['url' => 'https://operations.example.com'], ['url' => 'https://second.example.com']];

        yield 'operation' => [['servers' => $document, 'item' => $item, 'operation' => $operation], 'https://operations.example.com/users'];
        yield 'path item' => [['servers' => $document, 'item' => $item], 'https://items.example.com/users'];
        yield 'document' => [['servers' => $document], 'https://api.example.com/users'];
        yield 'none' => [[], 'https://example.com/users'];
        yield 'relative' => [['servers' => [['url' => '/v1/']]], 'https://example.com/v1/users'];
        yield 'scheme-relative' => [['servers' => [['url' => '//api.example.com/v1']]], 'https://api.example.com/v1/users'];
        yield 'host and port without a scheme' => [['servers' => [['url' => 'api.example.com:8080/v1']]], 'https://example.com/api.example.com:8080/v1/users'];
        yield 'trailing slash' => [['servers' => [['url' => 'https://api.example.com/v1/']]], 'https://api.example.com/v1/users'];
        yield 'variables' => [
            ['operation' => [['url' => 'https://{tenant}.example.com/{base}', 'variables' => ['tenant' => ['default' => 'acme']]]]],
            'https://acme.example.com/{base}/users',
        ];
    }

    /**
     * Test that the operation's first server wins over its path item's and the
     * document's, each variable at its default, over https when it is
     * scheme-relative, on example.com when it names no host.
     *
     * @param  array<string, mixed>  $servers
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('serverProvider')]
    public function testUrlIsOnTheNearestServer(array $servers, string $expected): void
    {
        $item = array_key_exists('item', $servers) ? ['servers' => $servers['item']] : [];
        $get  = array_key_exists('operation', $servers) ? ['servers' => $servers['operation']] : [];

        $document = ['paths' => ['/users' => [...$item, 'get' => $get]]];

        if (array_key_exists('servers', $servers)) {
            $document['servers'] = $servers['servers'];
        }

        self::assertSame($expected, $this->target($document, '/users')->url);
    }

    /**
     * Test that each path parameter, declared on the operation over its path
     * item and through a reference, takes its example, else its first named
     * example, else its schema's value, encoded, while one without a value or a
     * schema is left as it is.
     *
     * @return void
     */
    public function testPathParametersTakeTheirExamplesEncoded(): void
    {
        $path   = '/teams/{team}/members/{member}/{badge}/{content}/{missing}/{named}/{shared}';
        $target = $this->target([
            'paths' => [$path => [
                'parameters' => [['$ref' => '#/components/parameters/Team'], ['name' => 'member', 'in' => 'path', 'example' => 9]],
                'get'        => ['parameters' => [
                    ['name' => 'member', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ['name' => 'member', 'in' => 'path', 'example' => 7, 'schema' => ['type' => 'integer']],
                    ['name' => 'badge', 'in' => 'path', 'schema' => ['type' => 'object']],
                    ['name' => 'content', 'in' => 'path', 'content' => ['application/json' => ['schema' => ['type' => 'integer']]]],
                    ['name' => 'named', 'in' => 'path', 'schema' => ['type' => 'integer'], 'examples' => ['chosen' => ['value' => 42], 'other' => ['value' => 43]]],
                    ['name' => 'shared', 'in' => 'path', 'schema' => ['type' => 'integer'], 'examples' => ['shared' => ['$ref' => '#/components/examples/Shared']]],
                ]],
            ]],
            'components' => [
                'parameters' => ['Team' => ['name' => 'team', 'in' => 'path', 'schema' => ['type' => 'string', 'examples' => ['a b/c']]]],
                'examples'   => ['Shared' => ['value' => 5]],
            ],
        ], $path);

        self::assertSame('https://example.com/teams/a%20b%2Fc/members/7/{badge}/{content}/{missing}/42/5', $target->url);
    }

    /**
     * Test that the limit is the maximum the operation's or its path item's
     * limit parameter allows, through a reference to it or its schema, else
     * none.
     *
     * @return void
     */
    public function testLimitIsTheMaximumOfTheLimitParameter(): void
    {
        $limit = ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 1]];
        $get   = static fn (array $parameters): array => ['/users' => ['get' => ['parameters' => $parameters]]];

        self::assertSame(1, $this->target([
            'paths'      => $get([['$ref' => '#/components/parameters/Limit']]),
            'components' => ['parameters' => ['Limit' => $limit]],
        ], '/users')->limit);
        self::assertSame(1, $this->target(['paths' => ['/users' => ['parameters' => [$limit], 'get' => []]]], '/users')->limit);
        self::assertSame(1, $this->target([
            'paths'      => $get([[...$limit, 'schema' => ['$ref' => '#/components/schemas/Limit']]]),
            'components' => ['schemas' => ['Limit' => $limit['schema']]],
        ], '/users')->limit);
        self::assertNull($this->target(['paths' => $get([[...$limit, 'schema' => ['type' => 'integer']]])], '/users')->limit);
        self::assertNull($this->target(['paths' => $get([])], '/users')->limit);
    }

    /**
     * Test that a cursor seeks by the column given, else by "id".
     *
     * @return void
     */
    public function testCursorSeeksByTheColumnGivenElseId(): void
    {
        $document = ['paths' => ['/users' => ['get' => []]]];
        $schemas  = SchemaDocument::of($document);

        self::assertSame('users.id', PageTarget::of($schemas, new ExampleGenerator($schemas), '/users', 'get', 'users.id')->column);
        self::assertSame('id', $this->target($document, '/users')->column);
    }

    /**
     * Resolve the target of the GET operation at a path of a document.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $path
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\PageTarget
     */
    private function target(array $document, string $path): PageTarget
    {
        $schemas = SchemaDocument::of($document);

        return PageTarget::of($schemas, new ExampleGenerator($schemas), $path, 'get');
    }
}
