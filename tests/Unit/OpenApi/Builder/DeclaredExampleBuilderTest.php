<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Builder\DeclaredExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\RoutePathFormResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;
use Tests\Fixtures\OpenApi\PathParameterExampleController;
use Tests\Fixtures\OpenApi\PathResponseExampleController;
use Tests\TestCase;

/**
 * Tests for the builder attaching the examples an action declares.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(DeclaredExampleBuilder::class)]
final class DeclaredExampleBuilderTest extends TestCase
{
    use WritesDocsDirectories;

    /** A body standing in for the one the exporter derives */
    private const array CONTENT = ['application/json' => ['schema' => ['type' => 'object']]];

    /** An operation answering with that body */
    private const array OPERATION = ['responses' => [200 => ['description' => 'Done.', 'content' => self::CONTENT]]];

    /** A validation error response referencing its shared example beside another code's */
    private const array INVALID = [
        'description' => 'The request failed validation.',
        'content'     => ['application/json' => [
            'schema'   => ['oneOf' => [['$ref' => '#/components/schemas/Error10106'], ['$ref' => '#/components/schemas/Error20001']]],
            'examples' => [
                'Error10106' => ['$ref' => '#/components/examples/Error10106'],
                'Error20001' => ['$ref' => '#/components/examples/Error20001'],
            ],
        ]],
    ];

    /** A sign-in operation taking a JSON body and refusing an invalid one */
    private const array SIGN_IN = [
        'requestBody' => ['required' => true, 'content' => self::CONTENT],
        'responses'   => [200 => ['description' => 'Done.'], 422 => self::INVALID],
    ];

    /** The files the sign-in action names */
    private const array SIGN_IN_FILES = [
        'examples/auth/sign-in-password.json' => '{"method": "password", "email": "ada@example.com", "password": "correct-horse"}',
        'examples/auth/sign-in-passkey.json'  => '{"method": "passkey", "challenge": "9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e", "credential": {"id": "cred"}}',
        'examples/auth/sign-in-422.json'      => '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"email": ["Taken."]}}}',
    ];

    /** The files of the rejected sign-in actions, beside the sign-in error */
    private const array REJECTED_FILES = [
        'examples/auth/wrong-password-422.json' => '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"password": ["Wrong."]}}}',
        'examples/auth/widget-422.json'         => '{"error": {"status": 422, "code": 20001, "detail": "The widget is invalid."}}',
        'examples/auth/sign-in-400.json'        => '{"error": {"status": 400, "code": 10100, "detail": "Malformed."}}',
    ];

    /** The files the described sign-in action names */
    private const array DESCRIBED_FILES = [
        'examples/auth/sign-in-password.json'        => '{"method": "password", "email": "ada@example.com", "password": "correct-horse"}',
        'examples/auth/sign-in-passkey.example.json' => '{"summary": "Passkey", "description": "Signs in with a stored passkey.", "value": {"method": "passkey"}}',
        'examples/auth/signed-in.example.json'       => '{"summary": "Signed in", "value": {"data": {"token": "t"}}}',
        'examples/auth/sign-in-422.example.json'     => '{"summary": "Email taken", "description": "Another member holds the email.",'
            . ' "value": {"error": {"status": 422, "code": 10106}}}',
    ];

    /**
     * Test that the declared response examples are read for the audience and
     * attached to the success body in declaration order, the operation
     * otherwise kept.
     *
     * @return void
     */
    public function testDeclaredResponseExamplesAttachToTheSuccessBodyInOrder(): void
    {
        $this->useDocsDirectory([
            'examples/auth/signed-in.json'                    => '{"data": {"token": "shared", "meta": {}}}',
            'examples/auth/remembered.json'                   => '{"data": {"token": "remembered"}}',
            'audiences/internal/examples/auth/signed-in.json' => '{"data": {"token": "internal"}}',
        ]);

        $operation = ['responses' => self::OPERATION['responses'] + [401 => ['description' => 'Unauthenticated.']], 'security' => []];
        $route     = $this->route(PathResponseExampleController::class, 'signIn');
        $internal  = $this->builder()->withExamples($operation, $route, 'post', 'internal');
        $public    = $this->builder()->withExamples($operation, $route, 'post', 'public');

        self::assertSame(['responses', 'security'], array_keys($internal));
        self::assertSame($operation['responses'][401], $internal['responses'][401]);
        self::assertSame(
            '{"signed-in":{"value":{"data":{"token":"internal"}}},"remembered":{"value":{"data":{"token":"remembered"}}}}',
            json_encode($this->examplesOf($internal, 200), JSON_THROW_ON_ERROR),
        );
        self::assertSame('{"value":{"data":{"token":"shared","meta":{}}}}', json_encode($this->examplesOf($public, 200)['signed-in'], JSON_THROW_ON_ERROR));
    }

    /**
     * Test that a response example attaches under the status the action
     * declares.
     *
     * @return void
     */
    public function testResponseExampleAttachesUnderTheDeclaredStatus(): void
    {
        $this->useDocsDirectory(['examples/auth/signed-in.json' => '{"data": {}}']);

        $operation = ['responses' => [202 => ['description' => 'Accepted.', 'content' => self::CONTENT]]];
        $built     = $this->builder()->withExamples($operation, $this->route(PathResponseExampleController::class, 'queue'), 'post', 'public');

        self::assertSame(['queued'], array_keys($this->examplesOf($built, 202)));
    }

    /**
     * Test that an action, or a closure, declaring no example keeps its
     * operation.
     *
     * @return void
     */
    public function testUndeclaredActionKeepsItsOperation(): void
    {
        $operation = [...self::OPERATION, 'security' => []];

        self::assertSame($operation, $this->builder()->withExamples($operation, $this->route(PathResponseExampleController::class, 'bare'), 'post', 'public'));
        self::assertSame($operation, $this->builder()->withExamples($operation, $this->route(null, 'bare'), 'post', 'public'));
    }

    /**
     * Test that a response example declared on a body that is not a
     * DefinesSchema shape fails.
     *
     * @return void
     */
    public function testResponseExampleOnABodyThatIsNotAShapeFails(): void
    {
        $this->expectDeclarationFailure(sprintf(
            'The response example [anything] on %s::undocumented cannot be declared: the response body is not a DefinesSchema shape.'
            . ' A resource body\'s examples are generated, so give its fields example values instead.',
            PathResponseExampleController::class,
        ));

        $this->builder()->withExamples(self::OPERATION, $this->route(PathResponseExampleController::class, 'undocumented'), 'post', 'public');
    }

    /**
     * Test that a response example naming a status the action does not answer
     * with fails.
     *
     * @return void
     */
    public function testResponseExampleNamingAnotherStatusFails(): void
    {
        $this->expectDeclarationFailure(sprintf(
            'The response example [created] on %s::misdirected names status 201, but the action answers with 200.',
            PathResponseExampleController::class,
        ));

        $this->builder()->withExamples(self::OPERATION, $this->route(PathResponseExampleController::class, 'misdirected'), 'post', 'public');
    }

    /**
     * Test that a response example naming a status without a body fails.
     *
     * @return void
     */
    public function testResponseExampleNamingABodylessStatusFails(): void
    {
        $this->expectDeclarationFailure(sprintf('The response example [deleted] on %s::destroy names status 204, which has no body.', PathResponseExampleController::class));

        $operation = ['responses' => [204 => ['description' => 'Deleted.'], 404 => ['description' => 'Missing.', 'content' => self::CONTENT]]];

        $this->builder()->withExamples($operation, $this->route(PathResponseExampleController::class, 'destroy'), 'delete', 'public');
    }

    /**
     * Test that the declared request examples attach to the request body in
     * declaration order, its schema kept.
     *
     * @return void
     */
    public function testRequestExamplesAttachToTheRequestBodyInOrder(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $built = $this->builder()->withExamples(self::SIGN_IN, $this->route(PathDeclaredExampleController::class, 'signIn'), 'post', 'public');

        self::assertSame(
            '{"required":true,"content":{"application\/json":{"schema":{"type":"object"},"examples":{'
            . '"password":{"value":{"method":"password","email":"ada@example.com","password":"correct-horse"}},'
            . '"passkey":{"value":{"method":"passkey","challenge":"9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e","credential":{"id":"cred"}}}}}}}',
            json_encode($built['requestBody'], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Test that the request examples attach to a multipart body.
     *
     * @return void
     */
    public function testRequestExamplesAttachToAMultipartBody(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $operation = ['requestBody' => ['content' => ['multipart/form-data' => ['schema' => ['type' => 'object']]]]] + self::SIGN_IN;
        $built     = $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'signIn'), 'put', 'public');

        $examples = $built['requestBody']['content']['multipart/form-data']['examples'] ?? null;

        self::assertIsArray($examples);
        self::assertSame(['password', 'passkey'], array_keys($examples));
    }

    /**
     * Test that a request example on a verb sending a body the operation does
     * not document fails.
     *
     * @return void
     */
    public function testRequestExampleOnAnOperationWithoutARequestBodyFails(): void
    {
        $this->expectDeclarationFailure(sprintf(
            'The request example [password] on %s::undocumented cannot be declared: its PATCH operation documents no request body.',
            PathDeclaredExampleController::class,
        ));

        $this->builder()->withExamples(self::OPERATION, $this->route(PathDeclaredExampleController::class, 'undocumented', ['get', 'patch']), 'patch', 'public');
    }

    /**
     * Test that a request example on a route none of whose verbs sends a body
     * fails.
     *
     * @return void
     */
    public function testRequestExampleOnARouteSendingNoBodyFails(): void
    {
        $this->expectDeclarationFailure(sprintf(
            'The request example [password] on %s::undocumented cannot be declared: no verb of its route sends a body.',
            PathDeclaredExampleController::class,
        ));

        $this->builder()->withExamples(self::OPERATION, $this->route(PathDeclaredExampleController::class, 'undocumented', ['get', 'delete']), 'get', 'public');
    }

    /**
     * Test that a verb sending no body, beside one on its route that does, may
     * document no request body.
     *
     * @return void
     */
    public function testVerbSendingNoBodyBesideOneThatDoesMayDocumentNoBody(): void
    {
        $operation = ['tags' => ['Auth'], ...self::OPERATION];

        self::assertSame(
            $operation,
            $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'undocumented', ['get', 'post']), 'get', 'public'),
        );
    }

    /**
     * Test that a verb sending no body takes the request examples on the body
     * its route documents for it.
     *
     * @return void
     */
    public function testVerbSendingNoBodyTakesTheRequestExamplesOnTheBodyItDocuments(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $built = $this->builder()->withExamples(self::SIGN_IN, $this->route(PathDeclaredExampleController::class, 'signIn', ['get', 'post']), 'get', 'public');

        $examples = $built['requestBody']['content']['application/json']['examples'] ?? null;

        self::assertIsArray($examples);
        self::assertSame(['password', 'passkey'], array_keys($examples));
    }

    /**
     * Test that a declared error example replaces its code's shared example on
     * its status alone, under its own name and with no summary of its code's.
     *
     * @return void
     */
    public function testErrorExampleReplacesItsCodesSharedExampleUnderItsName(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $built = $this->builder()->withExamples(self::SIGN_IN, $this->route(PathDeclaredExampleController::class, 'signIn'), 'post', 'public');
        $media = $built['responses'][422]['content']['application/json'];

        self::assertSame(self::INVALID['content']['application/json']['schema'], $media['schema']);
        self::assertSame(
            '{"email-taken":{"value":{"error":{"status":422,"code":10106,"detail":"Invalid.","meta":{"email":["Taken."]}}}},'
            . '"Error20001":{"$ref":"#\/components\/examples\/Error20001"}}',
            json_encode($media['examples'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(self::SIGN_IN['responses'][200], $built['responses'][200]);
    }

    /**
     * Test that the examples declared for one code replace its shared example
     * in declaration order, between the untouched examples of other codes, on
     * each status.
     *
     * @return void
     */
    public function testErrorExamplesOfOneCodeReplaceItsSharedExampleInOrder(): void
    {
        $this->useDocsDirectory(self::REJECTED_FILES + self::SIGN_IN_FILES);

        $operation = ['responses' => [
            400 => $this->errorResponse(['Error10100']),
            422 => $this->errorResponse(['Error20001', 'Error10106', 'Error10201']),
        ]];

        $built = $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'rejectedSignIn'), 'post', 'public');

        self::assertSame(['malformed'], array_keys($this->examplesOf($built, 400)));
        self::assertSame(['Error20001', 'email-taken', 'wrong-password', 'Error10201'], array_keys($this->examplesOf($built, 422)));
        self::assertSame(
            '{"value":{"error":{"status":422,"code":10106,"detail":"Invalid.","meta":{"password":["Wrong."]}}}}',
            json_encode($this->examplesOf($built, 422)['wrong-password'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(['$ref' => '#/components/examples/Error10201'], $this->examplesOf($built, 422)['Error10201']);
    }

    /**
     * Test that the examples of codes declared interleaved on one status are
     * grouped at each code's position, and that one name serves two statuses.
     *
     * @return void
     */
    public function testErrorExamplesOfSeveralCodesTakeTheirCodesPositions(): void
    {
        $this->useDocsDirectory(self::REJECTED_FILES + self::SIGN_IN_FILES);

        $operation = ['responses' => [
            400 => $this->errorResponse(['Error10100']),
            422 => $this->errorResponse(['Error10106', 'Error20001']),
        ]];

        $built = $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'everyRejection'), 'post', 'public');

        self::assertSame(['email-taken', 'wrong-password', 'widget-failed'], array_keys($this->examplesOf($built, 422)));
        self::assertSame(
            '{"email-taken":{"value":{"error":{"status":400,"code":10100,"detail":"Malformed."}}}}',
            json_encode($this->examplesOf($built, 400), JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Provide the media type a request body is documented under.
     *
     * @return iterable<string, array{string}>
     */
    public static function requestMediaProvider(): iterable
    {
        yield 'JSON' => ['application/json'];
        yield 'multipart' => ['multipart/form-data'];
    }

    /**
     * Test that examples read from Example Object files carry their summary and
     * description beside their value, and a raw file its value alone.
     *
     * @param  string  $media
     * @return void
     */
    #[DataProvider('requestMediaProvider')]
    public function testExampleObjectFilesCarryTheirSummaryAndDescription(string $media): void
    {
        $this->useDocsDirectory(self::DESCRIBED_FILES);

        $operation = [
            'requestBody' => ['content' => [$media => ['schema' => ['type' => 'object']]]],
            'responses'   => [200 => self::OPERATION['responses'][200], 422 => self::INVALID],
        ];

        $built = $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'describedSignIn'), 'post', 'public');

        self::assertSame(
            '{"password":{"value":{"method":"password","email":"ada@example.com","password":"correct-horse"}},'
            . '"passkey":{"summary":"Passkey","description":"Signs in with a stored passkey.","value":{"method":"passkey"}}}',
            json_encode($built['requestBody']['content'][$media]['examples'] ?? null, JSON_THROW_ON_ERROR),
        );
        self::assertSame('{"signed-in":{"summary":"Signed in","value":{"data":{"token":"t"}}}}', json_encode($this->examplesOf($built, 200), JSON_THROW_ON_ERROR));
        self::assertSame(
            '{"summary":"Email taken","description":"Another member holds the email.","value":{"error":{"status":422,"code":10106}}}',
            json_encode($this->examplesOf($built, 422)['email-taken'], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Test that an Example Object error file whose value carries another error
     * fails.
     *
     * @return void
     */
    public function testExampleObjectErrorFileCarryingAnotherErrorFails(): void
    {
        $file = '{"summary": "Invalid", "value": {"error": {"status": 422, "code": 20001}}}';

        $this->useDocsDirectory(['examples/auth/sign-in-422.example.json' => $file] + self::DESCRIBED_FILES);

        $this->expectDeclarationFailure(sprintf(
            'The error example [email-taken] on %s::describedSignIn must carry status 422 and error code 10106, as declared.',
            PathDeclaredExampleController::class,
        ));

        $operation = ['requestBody' => self::SIGN_IN['requestBody'], 'responses' => [200 => self::OPERATION['responses'][200], 422 => self::INVALID]];

        $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'describedSignIn'), 'post', 'public');
    }

    /**
     * Provide an operation not answering the declared status with the declared
     * code.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unansweredErrorProvider(): iterable
    {
        $other = self::INVALID;

        unset($other['content']['application/json']['examples']['Error10106']);

        yield 'status not answered' => [['requestBody' => self::SIGN_IN['requestBody'], 'responses' => [200 => ['description' => 'Done.']]]];
        yield 'code not carried' => [['requestBody' => self::SIGN_IN['requestBody'], 'responses' => [422 => $other]]];
    }

    /**
     * Test that an error example for a status or code the operation does not
     * answer with fails.
     *
     * @param  array<string, mixed>  $operation
     * @return void
     */
    #[DataProvider('unansweredErrorProvider')]
    public function testErrorExampleTheOperationDoesNotAnswerFails(array $operation): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $this->expectDeclarationFailure(sprintf(
            'The error example [email-taken] on %s::signIn names status 422 with error code 10106, which the operation does not answer with.',
            PathDeclaredExampleController::class,
        ));

        $this->builder()->withExamples($operation, $this->route(PathDeclaredExampleController::class, 'signIn'), 'post', 'public');
    }

    /**
     * Provide an error example file carrying another error than declared.
     *
     * @return iterable<string, array{string}>
     */
    public static function mismatchedErrorProvider(): iterable
    {
        yield 'another code' => ['{"error": {"status": 422, "code": 20001, "detail": "Invalid."}}'];
        yield 'another status' => ['{"error": {"status": 400, "code": 10106, "detail": "Invalid."}}'];
        yield 'a status as a string' => ['{"error": {"status": "422", "code": 10106, "detail": "Invalid."}}'];
        yield 'no error' => ['{"status": 422, "code": 10106}'];
        yield 'not an object' => ['[422, 10106]'];
    }

    /**
     * Test that an error example file carrying another error than declared
     * fails.
     *
     * @param  string  $file
     * @return void
     */
    #[DataProvider('mismatchedErrorProvider')]
    public function testErrorExampleFileCarryingAnotherErrorFails(string $file): void
    {
        $this->useDocsDirectory(['examples/auth/sign-in-422.json' => $file] + self::SIGN_IN_FILES);

        $this->expectDeclarationFailure(sprintf(
            'The error example [email-taken] on %s::signIn must carry status 422 and error code 10106, as declared.',
            PathDeclaredExampleController::class,
        ));

        $this->builder()->withExamples(self::SIGN_IN, $this->route(PathDeclaredExampleController::class, 'signIn'), 'post', 'public');
    }

    /**
     * Test that each declared path parameter example is written after the
     * schema of its path parameter on every verb, leaving a query parameter of
     * the same name and a referenced parameter alone.
     *
     * @return void
     */
    public function testPathParameterExamplesAttachToTheirParameters(): void
    {
        $query     = ['name' => 'document', 'in' => 'query', 'schema' => ['type' => 'string']];
        $reference = ['$ref' => '#/components/parameters/Include'];
        $operation = ['parameters' => [
            $query,
            ['name' => 'document', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            $reference,
            ['name' => 'page', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
        ], ...self::OPERATION];

        $expected = [
            $query,
            ['name' => 'document', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'annual-report'],
            $reference,
            ['name' => 'page', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'example' => 2],
        ];

        foreach (['get', 'put'] as $verb) {

            $built = $this->builder()->withExamples($operation, $this->documentRoute('page', 1), $verb, 'public');

            self::assertSame($expected, $built['parameters'], $verb);
            self::assertSame(self::OPERATION['responses'], $built['responses'], $verb);
        }
    }

    /**
     * Test that a form omitting an optional parameter carries no example for
     * it.
     *
     * @return void
     */
    public function testFormOmittingAnOptionalParameterCarriesNoExampleForIt(): void
    {
        $operation = ['parameters' => [['name' => 'document', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], ...self::OPERATION];

        $built = $this->builder()->withExamples($operation, $this->documentRoute('page', 0), 'get', 'public');

        self::assertSame(
            [['name' => 'document', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'annual-report']],
            $built['parameters'],
        );
    }

    /**
     * Test that a path parameter named outside ASCII, as the router allows,
     * takes its declared example.
     *
     * @return void
     */
    public function testNonAsciiPathParameterTakesItsExample(): void
    {
        $route     = new Route(['GET'], 'cafes/{café}', [PathParameterExampleController::class, 'cafe']);
        $form      = (new RoutePathFormResolver)->resolve($route)[0];
        $operation = ['parameters' => [['name' => 'café', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], ...self::OPERATION];

        $built = $this->builder()->withExamples(
            $operation,
            new DocumentedRoute($route, PathParameterExampleController::class, 'cafe', $form, ['get'], null, 'Cafes', [], null, false, $form->path, null),
            'get',
            'public',
        );

        self::assertSame('le-procope', $built['parameters'][0]['example']);
    }

    /**
     * Test that a path parameter example naming no parameter of its route's
     * path fails, a parameter of its domain included.
     *
     * @return void
     */
    public function testPathParameterExampleOutsideTheRoutesPathFails(): void
    {
        $this->expectDeclarationFailure(sprintf(
            'The path parameter example [account] on %s::hosted cannot be declared: its route has no such path parameter.',
            PathParameterExampleController::class,
        ));

        $this->builder()->withExamples(self::OPERATION, $this->documentRoute('hosted', 0), 'get', 'public');
    }

    /**
     * Test that a path parameter example its route's path lacks fails when
     * declared after one it has.
     *
     * @return void
     */
    public function testPathParameterExampleDeclaredAfterAKnownOneFails(): void
    {
        $route = new Route(['GET'], 'documents/{document}', [PathParameterExampleController::class, 'page']);
        $form  = (new RoutePathFormResolver)->resolve($route)[0];

        $this->expectDeclarationFailure(sprintf(
            'The path parameter example [page] on %s::page cannot be declared: its route has no such path parameter.',
            PathParameterExampleController::class,
        ));

        $this->builder()->withExamples(
            self::OPERATION,
            new DocumentedRoute($route, PathParameterExampleController::class, 'page', $form, ['get'], null, 'Documents', [], null, false, $form->path, null),
            'get',
            'public',
        );
    }

    /**
     * Test that a path parameter example naming braced text the router does not
     * compile as a parameter fails.
     *
     * @return void
     */
    public function testPathParameterExampleNamingBracedTextFails(): void
    {
        $route = new Route(['GET'], 'documents/{page-number}', [PathParameterExampleController::class, 'literal']);
        $form  = (new RoutePathFormResolver)->resolve($route)[0];

        $this->expectDeclarationFailure(sprintf(
            'The path parameter example [page-number] on %s::literal cannot be declared: its route has no such path parameter.',
            PathParameterExampleController::class,
        ));

        $this->builder()->withExamples(
            self::OPERATION,
            new DocumentedRoute($route, PathParameterExampleController::class, 'literal', $form, ['get'], null, 'Documents', [], null, false, $form->path, null),
            'get',
            'public',
        );
    }

    /**
     * Read the examples of a built operation's body under the status.
     *
     * @param  array<string, mixed>  $operation
     * @param  int  $status
     * @return array<array-key, mixed>
     */
    private function examplesOf(array $operation, int $status): array
    {
        $examples = $operation['responses'][$status]['content']['application/json']['examples'] ?? null;

        self::assertIsArray($examples);

        return $examples;
    }

    /**
     * Build an error response referencing the shared examples by name.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function errorResponse(array $names): array
    {
        $references = array_map(static fn (string $name): array => ['$ref' => '#/components/examples/' . $name], $names);

        return ['description' => 'Failed.', 'content' => ['application/json' => ['schema' => ['type' => 'object'], 'examples' => array_combine($names, $references)]]];
    }

    /**
     * Expect an example declaration to fail with the message.
     *
     * @param  string  $message
     * @return void
     */
    private function expectDeclarationFailure(string $message): void
    {
        $this->expectException(ExampleDeclarationException::class);
        $this->expectExceptionMessage($message);
    }

    /**
     * Build a documented route on the verbs dispatching to the action, or to a
     * closure without a controller.
     *
     * @param  class-string|null  $controller
     * @param  string  $action
     * @param  non-empty-list<string>  $verbs
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private function route(?string $controller, string $action, array $verbs = ['post']): DocumentedRoute
    {
        $route = new Route(array_map(strtoupper(...), $verbs), 'sign-in', $controller === null ? static fn (): null => null : [$controller, $action]);
        $form  = (new RoutePathFormResolver)->resolve($route)[0];

        return new DocumentedRoute($route, $controller, $action, $form, $verbs, null, 'Auth', [], null, false, $form->path, null);
    }

    /**
     * Build a documented route reading a page of a document on an account's
     * domain, in the given path form, dispatching to the path parameter example
     * action.
     *
     * @param  string  $action
     * @param  int  $index
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoute
     */
    private function documentRoute(string $action, int $index): DocumentedRoute
    {
        $route = (new Route(['GET', 'PUT'], 'documents/{document}/{page?}', [PathParameterExampleController::class, $action]))->domain('{account}.example.com');
        $form  = (new RoutePathFormResolver)->resolve($route)[$index];

        return new DocumentedRoute($route, PathParameterExampleController::class, $action, $form, ['get', 'put'], null, 'Documents', [], null, false, $form->path, null);
    }

    /**
     * Build the builder over a catalogue registering no resource and the
     * validation and widget errors.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\DeclaredExampleBuilder
     */
    private function builder(): DeclaredExampleBuilder
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([]);
        $catalogue->method('getErrorCatalogue')->willReturn([
            new ErrorDescriptor(code: 10106, httpStatus: 422, title: 'Invalid Input', detail: 'The given data was invalid.'),
            new ErrorDescriptor(code: 20001, httpStatus: 422, title: null, detail: 'The widget is invalid.'),
        ]);

        $schemas = new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, new DefinedSchemaRegistry), new EnvelopeBuilder);

        return new DeclaredExampleBuilder($schemas);
    }
}
