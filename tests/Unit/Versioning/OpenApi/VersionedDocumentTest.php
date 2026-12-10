<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\Resources\FilterableUserResource;
use Tests\Fixtures\Resources\PostResource;

/**
 * Tests for an OpenAPI document being downgraded to an older API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionedDocument::class)]
final class VersionedDocumentTest extends TestCase
{
    /** @var string The action of the users index operation */
    private const string INDEX_ACTION = PathFixtureController::class . '@index';

    /** @var array<string, mixed> A declared success body */
    private const array DECLARED = ['schema' => ['$ref' => '#/components/schemas/FilterableUser'], 'examples' => ['Ada' => ['value' => ['name' => 'Ada']]]];

    /** @var array<string, mixed> An error body referencing its example */
    private const array ERROR = ['schema' => ['$ref' => '#/components/schemas/Error10001'], 'examples' => ['Error10001' => ['$ref' => '#/components/examples/Error10001']]];

    /**
     * Test that an operation is reshaped under every path and verb it is
     * documented at, named by its route name or its action, and a webhook under
     * its name.
     *
     * @return void
     */
    public function testOperationIsReshapedWhereverItIsDocumented(): void
    {
        $document = $this->document();

        $document->operation('users.index', static fn (array $operation): array => [...$operation, 'deprecated' => true]);
        $document->operation('\\' . PathFixtureController::class . '@store', static fn (array $operation): array => [...$operation, 'summary' => 'Create']);

        $document->operation('user.updated', static fn (array $operation): array => [...$operation, 'summary' => 'A user changed']);

        $paths = (array) $document->toArray()['paths'];

        self::assertSame(['tags' => ['User'], 'deprecated' => true], $paths['/users']['get']);
        self::assertSame(['tags' => ['User'], 'deprecated' => true], $paths['/members']['get']);
        self::assertSame(['tags' => ['User'], 'summary' => 'Create'], $paths['/users']['post']);
        self::assertSame(['user.updated' => ['post' => ['tags' => ['User'], 'summary' => 'A user changed']]], $document->toArray()['webhooks']);
    }

    /**
     * Test that an operation the document does not hold, or no longer holds at
     * an indexed path, is left alone.
     *
     * @return void
     */
    public function testUnheldOperationIsLeftAlone(): void
    {
        $document = $this->document();
        $original = $document->toArray();
        $reshape  = static fn (array $operation): array => [...$operation, 'deprecated' => true];

        $document->operation('reports.legacy', $reshape);
        $document->operation('users.show', $reshape);

        self::assertSame($original, $document->toArray());
    }

    /**
     * Test that a resource's component schema is reshaped.
     *
     * @return void
     */
    public function testResourceSchemaIsReshaped(): void
    {
        $document = $this->document();

        $document->schema(FilterableUserResource::class, static fn (array $schema): array => ['type' => 'object', 'required' => ['full_name']]);

        $schemas = (array) ((array) $document->toArray()['components'])['schemas'];

        self::assertSame(['type' => 'object', 'required' => ['full_name']], $schemas['FilterableUser']);
        self::assertSame(['type' => 'object'], $schemas['Error10001']);
    }

    /**
     * Test that reshaping the schema of a resource the document does not hold
     * fails naming the resource.
     *
     * @return void
     */
    public function testUndocumentedResourceSchemaFails(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No component schema documents the resource [' . PostResource::class . '].');

        $this->document()->schema(PostResource::class, static fn (array $schema): array => $schema);
    }

    /**
     * Test that removing an operation's examples clears its request body and
     * success responses, ranges included, leaving its other examples and every
     * other operation.
     *
     * @return void
     */
    public function testExamplesAreRemovedFromTheRequestAndSuccessBodies(): void
    {
        $document = new VersionedDocument([
            'paths' => [
                '/users' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object'], 'example' => ['name' => 'Ada']]]],
                        'responses'   => [
                            'default' => ['description' => 'Failed.', 'content' => ['application/json' => self::DECLARED]],
                            200       => ['description' => 'Found.', 'content' => ['application/json' => self::DECLARED]],
                            201       => [
                                'description' => 'Created.',
                                'content'     => ['text/plain' => 'Malformed.', 'application/json' => self::DECLARED, 'text/csv' => ['example' => 'name']],
                            ],
                            204   => ['description' => 'No content.', 'headers' => ['ETag' => ['$ref' => '#/components/headers/ETag']]],
                            299   => ['description' => 'Odd.', 'content' => ['application/json' => self::DECLARED]],
                            '2XX' => ['description' => 'Succeeded.', 'content' => ['application/json' => self::DECLARED]],
                            300   => ['description' => 'Moved.', 'content' => ['application/json' => self::DECLARED]],
                            500   => ['description' => 'Failed.', 'content' => ['application/json' => self::ERROR]],
                        ],
                    ],
                    'put'   => ['responses' => [200 => ['description' => 'Updated.', 'content' => ['application/json' => self::DECLARED]]]],
                    'patch' => ['tags' => ['User'], 'requestBody' => ['content' => ['application/json' => self::DECLARED]]],
                ],
            ],
        ], ['users.store' => [['paths', '/users', 'post']], 'users.update' => [['paths', '/users', 'put']], 'users.patch' => [['paths', '/users', 'patch']]]);

        $document->removeExamples('users.store');
        $document->removeExamples('users.patch');

        $operations = (array) ((array) $document->toArray()['paths'])['/users'];
        $schema     = ['schema' => self::DECLARED['schema']];

        self::assertSame([
            'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            'responses'   => [
                'default' => ['description' => 'Failed.', 'content' => ['application/json' => self::DECLARED]],
                200       => ['description' => 'Found.', 'content' => ['application/json' => $schema]],
                201       => ['description' => 'Created.', 'content' => ['text/plain' => 'Malformed.', 'application/json' => $schema, 'text/csv' => []]],
                204       => ['description' => 'No content.', 'headers' => ['ETag' => ['$ref' => '#/components/headers/ETag']]],
                299       => ['description' => 'Odd.', 'content' => ['application/json' => $schema]],
                '2XX'     => ['description' => 'Succeeded.', 'content' => ['application/json' => $schema]],
                300       => ['description' => 'Moved.', 'content' => ['application/json' => self::DECLARED]],
                500       => ['description' => 'Failed.', 'content' => ['application/json' => self::ERROR]],
            ],
        ], $operations['post']);
        self::assertSame(['responses' => [200 => ['description' => 'Updated.', 'content' => ['application/json' => self::DECLARED]]]], $operations['put']);
        self::assertSame(['tags' => ['User'], 'requestBody' => ['content' => ['application/json' => $schema]]], $operations['patch']);
    }

    /**
     * Test that removing an operation's examples points each error example it
     * declares back at its code's shared example, under any status outside the
     * success range, leaving its other examples.
     *
     * @return void
     */
    public function testRemovingExamplesRestoresTheSharedErrorExamples(): void
    {
        $declared = ['summary' => 'Invalid Input', 'value' => ['error' => ['status' => 422, 'code' => 10106, 'detail' => 'Invalid.']]];
        $examples = ['MyError1' => $declared, 'Error10106' => $declared, 'Error20001' => ['$ref' => '#/components/examples/Error20001'], 'Error1-alt' => $declared];
        $restored = ['Error10001' => ['$ref' => '#/components/examples/Error10001']];
        $media    = ['schema' => ['$ref' => '#/components/schemas/Error10106'], 'examples' => $examples];
        $document = new VersionedDocument(['paths' => ['/sign-in' => ['post' => ['responses' => [
            422       => ['description' => 'Invalid.', 'content' => ['text/plain' => 'Malformed.', 'text/csv' => [], 'application/json' => $media]],
            500       => 'Malformed.',
            '5XX'     => ['description' => 'Failed.'],
            'default' => ['description' => 'Failed.', 'content' => ['application/json' => ['examples' => ['Error10001' => $declared]]]],
            1200      => ['description' => 'Odd.', 'content' => ['application/json' => ['examples' => ['Error10001' => $declared]]]],
            2000      => ['description' => 'Odd.', 'content' => ['application/json' => ['examples' => ['Error10001' => $declared]]]],
        ]]]]], ['auth.sign-in' => [['paths', '/sign-in', 'post']]]);

        $document->removeExamples('auth.sign-in');

        $responses = ((array) ((array) $document->toArray()['paths'])['/sign-in'])['post']['responses'];
        $content   = $responses[422]['content'];

        self::assertIsArray($content);
        self::assertSame(['text/plain' => 'Malformed.', 'text/csv' => []], array_slice($content, 0, 2));
        self::assertSame([
            'MyError1'   => $declared,
            'Error10106' => ['$ref' => '#/components/examples/Error10106'],
            'Error20001' => ['$ref' => '#/components/examples/Error20001'],
            'Error1-alt' => $declared,
        ], $content['application/json']['examples']);
        self::assertSame('Malformed.', $responses[500]);
        self::assertSame(['description' => 'Failed.'], $responses['5XX']);
        self::assertSame($restored, $responses['default']['content']['application/json']['examples']);
        self::assertSame($restored, $responses[1200]['content']['application/json']['examples']);
        self::assertSame($restored, $responses[2000]['content']['application/json']['examples']);
    }

    /**
     * Test that removing an operation's examples clears those of its path
     * parameters, leaving its other parameters.
     *
     * @return void
     */
    public function testRemoveExamplesDropsPathParameterExamples(): void
    {
        $header   = ['name' => 'If-Match', 'in' => 'header', 'schema' => ['type' => 'string'], 'example' => '"v1"'];
        $query    = ['name' => 'user', 'in' => 'query', 'schema' => ['type' => 'string'], 'example' => 'ada'];
        $document = new VersionedDocument(['paths' => ['/users/{user}/{tab}' => ['put' => ['parameters' => [
            $query,
            ['name' => 'user', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'example' => 42],
            $header,
            ['name' => 'tab', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'examples' => ['posts' => ['value' => 'posts']]],
            ['$ref' => '#/components/parameters/Include'],
            'Malformed.',
        ]]]]], ['users.update' => [['paths', '/users/{user}/{tab}', 'put']]]);

        $document->removeExamples('users.update');

        self::assertSame(
            [
                $query,
                ['name' => 'user', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                $header,
                ['name' => 'tab', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                ['$ref' => '#/components/parameters/Include'],
                'Malformed.',
            ],
            ((array) ((array) $document->toArray()['paths'])['/users/{user}/{tab}'])['put']['parameters'],
        );
    }

    /**
     * Test that removing the examples of an operation without a request body or
     * responses leaves it as it is.
     *
     * @return void
     */
    public function testRemovingExamplesLeavesABodilessOperation(): void
    {
        $document = $this->document();
        $original = $document->toArray();

        $document->removeExamples('users.index');

        self::assertSame($original, $document->toArray());
    }

    /**
     * Test that the whole document can be replaced.
     *
     * @return void
     */
    public function testWholeDocumentIsReplaced(): void
    {
        $document = $this->document();

        $document->replace(['openapi' => '3.1.0']);

        self::assertSame(['openapi' => '3.1.0'], $document->toArray());
    }

    /**
     * Build a document holding the users index at two paths, the users store, a
     * user webhook, and an indexed show the document no longer holds.
     *
     * @return \SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument
     */
    private function document(): VersionedDocument
    {
        return new VersionedDocument(
            [
                'paths' => [
                    '/users'   => ['get' => ['tags' => ['User']], 'post' => ['tags' => ['User']]],
                    '/members' => ['get' => ['tags' => ['User']]],
                ],
                'webhooks'   => ['user.updated' => ['post' => ['tags' => ['User']]]],
                'components' => ['schemas' => ['Error10001' => ['type' => 'object'], 'FilterableUser' => ['type' => 'object']]],
            ],
            [
                'users.index'                           => [['paths', '/users', 'get'], ['paths', '/members', 'get']],
                self::INDEX_ACTION                      => [['paths', '/users', 'get'], ['paths', '/members', 'get']],
                PathFixtureController::class . '@store' => [['paths', '/users', 'post']],
                'users.show'                            => [['paths', '/users/{user}', 'get']],
                'user.updated'                          => [['webhooks', 'user.updated', 'post']],
            ],
        );
    }
}
