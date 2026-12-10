<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Examples;

use Illuminate\Pagination\Cursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposer;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposition;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException;

/**
 * Tests for the example composer.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleComposer::class)]
#[CoversClass(ExampleComposition::class)]
final class ExampleComposerTest extends TestCase
{
    /**
     * Test that every JSON request body and success body gets an example, while
     * error, multipart and already exemplified bodies keep theirs.
     *
     * @return void
     */
    public function testRequestAndSuccessBodiesGetAnExample(): void
    {
        $object  = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']];
        $error   = ['schema' => $object];
        $upload  = ['schema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]];
        $present = ['schema' => $object, 'examples' => ['given' => ['value' => ['name' => 'Ada']]]];

        $composition = (new ExampleComposer)->compose(['paths' => ['/users' => [
            'put' => [
                'requestBody' => ['content' => ['multipart/form-data' => $upload]],
                'responses'   => [200 => ['content' => ['application/json' => $present]]],
            ],
            'post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => $object]]],
                'responses'   => [201 => ['content' => ['application/json' => ['schema' => $object]]], 422 => ['content' => ['application/json' => $error]]],
            ],
        ]]], 'public');

        $operations = $composition->document['paths']['/users'];
        $generated  = '{"default":{"value":{"name":"string"}}}';

        self::assertSame($generated, json_encode($operations['post']['requestBody']['content']['application/json']['examples'], JSON_THROW_ON_ERROR));
        self::assertSame($generated, json_encode($operations['post']['responses'][201]['content']['application/json']['examples'], JSON_THROW_ON_ERROR));
        self::assertSame($object, $operations['post']['responses'][201]['content']['application/json']['schema']);
        self::assertSame($error, $operations['post']['responses'][422]['content']['application/json']);
        self::assertSame($upload, $operations['put']['requestBody']['content']['multipart/form-data']);
        self::assertSame($present, $operations['put']['responses'][200]['content']['application/json']);
        self::assertSame([], $composition->skipped);
    }

    /**
     * Test that a webhook's request body gets an example, its missing field
     * reported with the response remedy and a carried example checked.
     *
     * @return void
     */
    public function testWebhookRequestBodyGetsAnExampleGeneratedAsAResponse(): void
    {
        $object = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']];

        $composition = (new ExampleComposer)->compose(['webhooks' => ['user.updated' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => $object]]],
            'responses'   => ['2XX' => ['description' => 'Accepted.']],
        ]]]], 'public');

        $webhooks = $composition->document['webhooks'];

        self::assertSame(
            '{"default":{"value":{"name":"string"}}}',
            json_encode($webhooks['user.updated']['post']['requestBody']['content']['application/json']['examples'], JSON_THROW_ON_ERROR),
        );

        try {
            (new ExampleComposer)->compose(['webhooks' => ['user.updated' => ['post' => ['requestBody' => ['content' => ['application/json' => [
                'schema'   => $object,
                'examples' => ['created' => ['value' => ['name' => 5]]],
            ]]]]]]], 'public');

            self::fail('The mismatched webhook example was accepted.');
        } catch (ExampleMismatchException $exception) {
            self::assertSame(
                'The declared example [created] for webhook user.updated request body in the [public] audience does not match its schema at /name:'
                    . ' The data (integer) must match the type: string',
                $exception->getMessage(),
            );
        }

        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for webhook user.updated request body in the [public] audience: none of its values satisfies the schema at'
            . ' #/webhooks/user.updated/post/requestBody/content/application~1json/schema/properties/code.'
            . ' Give the field a value with ->openapi()->example(), or an examples keyword in its DefinesSchema.',
        );

        (new ExampleComposer)->compose(['webhooks' => ['user.updated' => ['post' => ['requestBody' => ['content' => ['application/json' => [
            'schema' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$']], 'required' => ['code']],
        ]]]]]]], 'public');
    }

    /**
     * Test that a body needing an undocumented field is reported, while the
     * envelope of a wholly undocumented body is left quietly.
     *
     * @return void
     */
    public function testUndocumentedFieldIsReportedUnlessTheBodyIsTheUndocumentedEnvelope(): void
    {
        $data   = ['type' => 'object', 'properties' => ['meta' => ['x-undocumented' => true]], 'required' => ['meta']];
        $partly = ['type' => 'object', 'properties' => ['data' => $data], 'required' => ['data']];
        $wholly = ['type' => 'object', 'properties' => ['data' => ['x-undocumented' => true]], 'required' => ['data']];

        $beside = ['type' => 'object', 'properties' => ['data' => ['x-undocumented' => true], 'id' => ['type' => 'integer']], 'required' => ['data']];

        $composition = (new ExampleComposer)->compose(['paths' => [
            '/partly' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => $partly]]]]]],
            '/wholly' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => $wholly]]]]]],
            '/beside' => ['post' => ['requestBody' => ['content' => ['application/json' => ['schema' => $beside]]]]],
            '/fully'  => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => ['type' => 'boolean']]]]]]],
        ]], 'public');

        self::assertSame(
            [
                'No example for GET /partly response 200 in the [public] audience: the value at'
                . ' #/paths/~1partly/get/responses/200/content/application~1json/schema/properties/data/properties/meta is undocumented.',
                'No example for POST /beside request body in the [public] audience: the value at'
                . ' #/paths/~1beside/post/requestBody/content/application~1json/schema/properties/data is undocumented.',
            ],
            $composition->skipped,
        );
        self::assertArrayNotHasKey('examples', (array) $composition->document['paths']['/partly']['get']['responses'][200]['content']['application/json']);
        self::assertArrayNotHasKey('examples', (array) $composition->document['paths']['/wholly']['get']['responses'][200]['content']['application/json']);
        self::assertSame(['default' => ['value' => true]], $composition->document['paths']['/fully']['get']['responses'][200]['content']['application/json']['examples']);
    }

    /**
     * Test that a required request field the generator finds no value for
     * fails, naming its pointer and the request remedy.
     *
     * @return void
     */
    public function testUnsatisfiedRequestFieldFails(): void
    {
        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for POST /members request body in the [public] audience: none of its values satisfies the schema at'
            . ' #/paths/~1members/post/requestBody/content/application~1json/schema/properties/code. Give the field a value with fieldExamples() on its rules source.',
        );

        (new ExampleComposer)->compose(['paths' => ['/members' => ['post' => ['requestBody' => ['content' => ['application/json' => [
            'schema' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$']], 'required' => ['code']],
        ]]]]]]], 'public');
    }

    /**
     * Test that a required response field the generator finds no value for
     * fails, naming its pointer and the response remedy.
     *
     * @return void
     */
    public function testUnsatisfiedResponseFieldFails(): void
    {
        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for GET /codes response 200 in the [internal] audience: none of its values satisfies the schema at'
            . ' #/components/schemas/Code/properties/code. Give the field a value with ->openapi()->example(), or an examples keyword in its DefinesSchema.',
        );

        (new ExampleComposer)->compose([
            'paths'      => ['/codes' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Code']]]]]]]],
            'components' => ['schemas' => ['Code' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$']], 'required' => ['code']]]],
        ], 'internal');
    }

    /**
     * Test that a generated example its schema rejects fails, as an ambiguous
     * union does.
     *
     * @return void
     */
    public function testGeneratedExampleItsSchemaRejectsFails(): void
    {
        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The generated example [Alternative1] for GET /shapes response 200 in the [public] audience does not match its schema'
            . ' at /data: The data should match exactly one schema',
        );

        (new ExampleComposer)->compose(['paths' => ['/shapes' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => [
            'type'       => 'object',
            'properties' => ['data' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 0]], 'required' => ['id']],
            ]]],
            'required' => ['data'],
        ]]]]]]]]], 'public');
    }

    /**
     * Test that the examples a document already carries are validated before
     * any is generated.
     *
     * @return void
     */
    public function testCarriedExamplesAreValidatedFirst(): void
    {
        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage('The schema example [0] for #/paths/~1members/post/requestBody/content/application~1json/schema/properties/code in the [public] audience');

        (new ExampleComposer)->compose(['paths' => ['/members' => ['post' => ['requestBody' => ['content' => ['application/json' => [
            'schema' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'examples' => ['abc']]], 'required' => ['code']],
        ]]]]]]], 'public');
    }

    /**
     * Test that each named resource schema gets the example its responses hold,
     * a resource only ever nested included, while an unnamed schema gets none.
     *
     * @return void
     */
    public function testResourceSchemasGetTheExampleTheirResponsesHold(): void
    {
        $status = ['type' => 'string', 'enum' => ['active']];
        $team   = ['type' => 'object', 'properties' => ['lead' => ['$ref' => '#/components/schemas/User']], 'required' => ['lead']];
        $user   = [
            'type'             => 'object',
            'properties'       => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'bio' => ['type' => 'string']],
            'required'         => ['id'],
            'x-default-fields' => ['name'],
        ];

        $composition = (new ExampleComposer)->compose([
            'paths' => ['/teams' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => [
                'type'       => 'object',
                'properties' => ['data' => ['$ref' => '#/components/schemas/Team']],
                'required'   => ['data'],
            ]]]]]]]],
            'components' => ['schemas' => ['User' => $user, 'Team' => $team, 'Status' => $status]],
        ], 'public', ['Team', 'User']);

        $schemas = $composition->document['components']['schemas'];
        $body    = $composition->document['paths']['/teams']['get']['responses'][200]['content']['application/json'];

        self::assertSame('[{"lead":{"id":1,"name":"string"}}]', json_encode($schemas['Team']['examples'], JSON_THROW_ON_ERROR));
        self::assertSame('{"default":{"value":{"data":{"lead":{"id":1,"name":"string"}}}}}', json_encode($body['examples'], JSON_THROW_ON_ERROR));
        self::assertSame('[{"id":1,"name":"string"}]', json_encode($schemas['User']['examples'], JSON_THROW_ON_ERROR));
        self::assertSame($status, $schemas['Status']);
        self::assertSame([], $composition->skipped);
    }

    /**
     * Test that a resource schema needing an undocumented value is reported and
     * left without an example, while the next still gets one.
     *
     * @return void
     */
    public function testUndocumentedResourceSchemaIsReportedAndTheNextStillGetsOne(): void
    {
        $opaque = ['type' => 'object', 'properties' => ['meta' => ['x-undocumented' => true]], 'required' => ['meta']];

        $composition = (new ExampleComposer)->compose(['components' => ['schemas' => [
            'Opaque' => $opaque,
            'Plain'  => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
        ]]], 'public', ['Opaque', 'Plain']);

        self::assertSame(
            ['No example for #/components/schemas/Opaque in the [public] audience: the value at #/components/schemas/Opaque/properties/meta is undocumented.'],
            $composition->skipped,
        );
        self::assertSame($opaque, $composition->document['components']['schemas']['Opaque']);
        self::assertSame('[{"id":1}]', json_encode($composition->document['components']['schemas']['Plain']['examples'], JSON_THROW_ON_ERROR));
    }

    /**
     * Test that a resource schema the generator finds no value for fails,
     * naming its pointer and the response remedy.
     *
     * @return void
     */
    public function testUnsatisfiedResourceSchemaFails(): void
    {
        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for #/components/schemas/Code in the [public] audience: none of its values satisfies the schema at'
            . ' #/components/schemas/Code/properties/code. Give the field a value with ->openapi()->example(), or an examples keyword in its DefinesSchema.',
        );

        (new ExampleComposer)->compose(['components' => ['schemas' => [
            'Code' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$']], 'required' => ['code']],
        ]]], 'public', ['Code']);
    }

    /**
     * Test that a resource example its schema rejects fails, as an ambiguous
     * union does.
     *
     * @return void
     */
    public function testResourceExampleItsSchemaRejectsFails(): void
    {
        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The generated example [0] for #/components/schemas/Shape in the [public] audience does not match its schema'
            . ' at /data: The data should match exactly one schema',
        );

        (new ExampleComposer)->compose(['components' => ['schemas' => ['Shape' => [
            'type'       => 'object',
            'properties' => ['data' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 0]], 'required' => ['id']],
            ]]],
            'required' => ['data'],
        ]]]], 'public', ['Shape']);
    }

    /**
     * Test that a body keeps one example per shape of a union inside its
     * resource, while the resource schema holds the first.
     *
     * @return void
     */
    public function testBodiesKeepTheirShapesBesideTheResourceExample(): void
    {
        $composition = (new ExampleComposer)->compose([
            'paths' => ['/nodes' => ['get' => ['responses' => [200 => ['content' => ['application/json' => ['schema' => [
                'type'       => 'object',
                'properties' => ['data' => ['$ref' => '#/components/schemas/Node']],
                'required'   => ['data'],
            ]]]]]]]],
            'components' => ['schemas' => ['Node' => [
                'type'       => 'object',
                'properties' => ['kind' => ['oneOf' => [['const' => 'a'], ['const' => 'b']]]],
                'required'   => ['kind'],
            ]]],
        ], 'public', ['Node']);

        self::assertSame(
            '{"Alternative1":{"summary":"Alternative 1","value":{"data":{"kind":"a"}}},"Alternative2":{"summary":"Alternative 2","value":{"data":{"kind":"b"}}}}',
            json_encode($composition->document['paths']['/nodes']['get']['responses'][200]['content']['application/json']['examples'], JSON_THROW_ON_ERROR),
        );
        self::assertSame('[{"kind":"a"}]', json_encode($composition->document['components']['schemas']['Node']['examples'], JSON_THROW_ON_ERROR));
    }

    /**
     * Test that a response page links on its operation's server and path and
     * seeks by its operation's column, while a request body of the same shape
     * keeps its generated value.
     *
     * @return void
     */
    public function testResponsePagesLinkOnTheirOperationAndSeekByItsColumn(): void
    {
        $envelopes = new EnvelopeBuilder;
        $page      = ['content' => ['application/json' => ['schema' => $envelopes->cursorCollectionEnvelope('#/components/schemas/Team')]]];

        $composition = (new ExampleComposer)->compose([
            'servers'    => [['url' => 'https://api.example.com']],
            'paths'      => ['/teams' => ['get' => ['responses' => [200 => $page]], 'post' => ['requestBody' => $page]]],
            'components' => ['schemas' => [...$envelopes->buildSchemas(), 'Team' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]]],
        ], 'public', [], ['/teams' => ['get' => 'teams.id']]);

        $operations = $composition->document['paths']['/teams'];
        $response   = $operations['get']['responses'][200]['content']['application/json']['examples']['default']['value'];
        $request    = $operations['post']['requestBody']['content']['application/json']['examples']['default']['value'];

        self::assertInstanceOf(\stdClass::class, $response);
        self::assertInstanceOf(\stdClass::class, $request);
        self::assertSame('https://api.example.com/teams?cursor=' . (new Cursor(['teams.id' => 2]))->encode() . '&limit=2', $response->links['self']);
        self::assertSame('[{"id":1}]', json_encode($request->data, JSON_THROW_ON_ERROR));
    }

    /**
     * Test that every path parameter without an example gets the one its schema
     * yields, leaving a path parameter carrying one and every query or header
     * parameter as they are.
     *
     * @return void
     */
    public function testPathParametersGetAnExample(): void
    {
        $declared = ['name' => 'version', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'example' => 3];
        $listed   = ['name' => 'format', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'examples' => ['pdf' => ['value' => 'pdf']]];
        $query    = ['name' => 'include', 'in' => 'query', 'schema' => ['type' => 'string']];
        $header   = ['name' => 'If-Match', 'in' => 'header', 'schema' => ['type' => 'string']];
        $document = ['name' => 'document', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']];
        $page     = ['name' => 'page', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 0]];

        $composition = (new ExampleComposer)->compose(['paths' => ['/documents/{document}/{page}/{version}/{format}' => ['put' => [
            'parameters' => [
                $query,
                $declared,
                $document,
                $listed,
                $header,
                $page,
            ],
            'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'boolean']]]],
        ]]]], 'public');

        $operation = $composition->document['paths']['/documents/{document}/{page}/{version}/{format}']['put'];

        self::assertSame(
            [
                $query,
                $declared,
                [...$document, 'example' => '123e4567-e89b-42d3-a456-426614174000'],
                $listed,
                $header,
                [...$page, 'example' => 1],
            ],
            $operation['parameters'],
        );
        self::assertSame(['default' => ['value' => true]], $operation['requestBody']['content']['application/json']['examples']);
        self::assertSame([], $composition->skipped);
    }

    /**
     * Test that a path parameter a path item or the components declare gets its
     * example where it is declared.
     *
     * @return void
     */
    public function testSharedPathParametersGetAnExampleWhereDeclared(): void
    {
        $parameter = ['name' => 'code', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];

        $composition = (new ExampleComposer)->compose([
            'paths'      => ['/codes/{code}' => ['parameters' => [$parameter]]],
            'components' => ['parameters' => ['Code' => $parameter]],
        ], 'public');

        self::assertSame(
            [
                'paths'      => ['/codes/{code}' => ['parameters' => [[...$parameter, 'example' => 1]]]],
                'components' => ['parameters' => ['Code' => [...$parameter, 'example' => 1]]],
            ],
            $composition->document,
        );
    }

    /**
     * Test that a path parameter the generator finds no value for fails, naming
     * its pointer and the attribute declaring one.
     *
     * @return void
     */
    public function testUnsatisfiedPathParameterFails(): void
    {
        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for GET /codes/{code} path parameter code in the [public] audience: none of its values satisfies the schema at'
            . ' #/paths/~1codes~1{code}/get/parameters/0/schema. Declare one with #[PathParameterExample] on the action.',
        );

        (new ExampleComposer)->compose($this->pathParameterDocument(['type' => 'string', 'pattern' => '^[A-Z]{3}$']), 'public');
    }

    /**
     * Test that a path parameter whose schema admits no value fails, naming
     * that schema rather than a remedy.
     *
     * @return void
     */
    public function testEmptyEnumPathParameterFailsWithoutTheRemedy(): void
    {
        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for GET /codes/{code} path parameter code in the [public] audience:'
            . ' the schema at #/components/schemas/Code admits no value.',
        );

        (new ExampleComposer)->compose(
            [...$this->pathParameterDocument(['$ref' => '#/components/schemas/Code']), 'components' => ['schemas' => ['Code' => ['type' => 'string', 'enum' => []]]]],
            'public',
        );
    }

    /**
     * Test that an undocumented path parameter is reported and left without an
     * example, while the next one still gets its own.
     *
     * @return void
     */
    public function testUndocumentedPathParameterIsReported(): void
    {
        $page     = ['name' => 'page', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];
        $document = $this->pathParameterDocument(['x-undocumented' => true]);

        $document['paths']['/codes/{code}']['get']['parameters'][] = $page;

        $composition = (new ExampleComposer)->compose($document, 'public');

        self::assertSame(
            ['No example for GET /codes/{code} path parameter code in the [public] audience: the value at #/paths/~1codes~1{code}/get/parameters/0/schema is undocumented.'],
            $composition->skipped,
        );
        self::assertSame(
            [$document['paths']['/codes/{code}']['get']['parameters'][0], [...$page, 'example' => 1]],
            $composition->document['paths']['/codes/{code}']['get']['parameters'],
        );
    }

    /**
     * Test that a generated path parameter example its schema rejects fails, as
     * an ambiguous union does.
     *
     * @return void
     */
    public function testGeneratedPathParameterExampleItsSchemaRejectsFails(): void
    {
        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The generated example [0] for GET /codes/{code} path parameter code in the [public] audience does not match its schema',
        );

        (new ExampleComposer)->compose($this->pathParameterDocument(['oneOf' => [['type' => 'string'], ['type' => 'string', 'minLength' => 1]]]), 'public');
    }

    /**
     * Test that a declared path parameter example its schema rejects fails.
     *
     * @return void
     */
    public function testDeclaredPathParameterExampleItsSchemaRejectsFails(): void
    {
        $document = $this->pathParameterDocument(['type' => 'integer']);

        $document['paths']['/codes/{code}']['get']['parameters'][0]['example'] = 'abc';

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The declared example [example] for GET /codes/{code} path parameter code in the [public] audience does not match its schema',
        );

        (new ExampleComposer)->compose($document, 'public');
    }

    /**
     * Build a document whose one operation takes a code path parameter of the
     * schema.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function pathParameterDocument(array $schema): array
    {
        return ['paths' => ['/codes/{code}' => ['get' => ['parameters' => [['name' => 'code', 'in' => 'path', 'required' => true, 'schema' => $schema]]]]]];
    }
}
