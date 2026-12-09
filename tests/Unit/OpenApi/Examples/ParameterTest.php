<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Examples\Parameter;

/**
 * Tests for the documented parameter listing.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Parameter::class)]
final class ParameterTest extends TestCase
{
    /**
     * Test that every named schema-based parameter of a path item, its
     * operations and the components is listed in document order, and no
     * reference, parameter without a name or location, or parameter without a
     * schema is.
     *
     * @return void
     */
    public function testEverySchemaBasedParameterIsListedWhereItIsDeclared(): void
    {
        $schema  = ['type' => 'string'];
        $version = ['name' => 'version', 'in' => 'header', 'schema' => $schema];

        $parameters = Parameter::in([
            'paths' => [
                '/documents/{document}' => [
                    'parameters' => [['name' => 'document', 'in' => 'path', 'schema' => $schema]],
                    'summary'    => 'Documents.',
                    'put'        => ['parameters' => [
                        ['$ref' => '#/components/parameters/Fields'],
                        ['name' => 'If-Match', 'in' => 'header', 'schema' => $schema],
                        ['name' => 'filter', 'in' => 'query', 'content' => ['application/json' => ['schema' => $schema]]],
                        'none',
                        ['in' => 'header', 'schema' => $schema],
                        ['name' => 'X-Trace', 'schema' => $schema],
                        ['name' => 'Idempotency-Key', 'in' => 'header', 'schema' => $schema],
                    ]],
                    'get' => ['responses' => []],
                ],
                '/empty' => 'none',
            ],
            'components' => ['parameters' => ['Fields' => ['$ref' => '#/components/parameters/Other'], 'Api/Version' => $version, 'Broken' => 'none']],
        ]);

        self::assertSame([
            ['/documents/{document} path parameter document', ['paths', '/documents/{document}', 'parameters', 0]],
            ['PUT /documents/{document} header parameter If-Match', ['paths', '/documents/{document}', 'put', 'parameters', 1]],
            ['PUT /documents/{document} header parameter Idempotency-Key', ['paths', '/documents/{document}', 'put', 'parameters', 6]],
            ['#/components/parameters/Api~1Version', ['components', 'parameters', 'Api/Version']],
        ], array_map(static fn (Parameter $parameter): array => [$parameter->target, $parameter->keys], $parameters));
        self::assertSame($version, $parameters[3]->parameter);
    }

    /**
     * Test that a document without paths or parameter components has no
     * parameters.
     *
     * @return void
     */
    public function testDocumentWithoutParametersHasNone(): void
    {
        self::assertSame([], Parameter::in(['openapi' => '3.1.0']));
        self::assertSame([], Parameter::in(['paths' => ['/users' => ['get' => 'none']], 'components' => ['parameters' => 'none']]));
    }

    /**
     * Test that the schema pointer escapes each key leading to it.
     *
     * @return void
     */
    public function testSchemaPointerEscapesEachKey(): void
    {
        $parameter = new Parameter('PUT /documents/{document} header parameter If-Match', ['paths', '/documents/{document}', 'put', 'parameters', 1], []);

        self::assertSame('/paths/~1documents~1{document}/put/parameters/1/schema', $parameter->schemaPointer());
    }
}
