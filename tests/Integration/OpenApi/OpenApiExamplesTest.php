<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\OpenApi\Examples\Body;
use SineMacula\ApiToolkit\OpenApi\Examples\DeclaredExample;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleComposer;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDirectory;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleFileAudit;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleValidator;
use SineMacula\ApiToolkit\OpenApi\Examples\PageExample;
use SineMacula\ApiToolkit\OpenApi\Examples\PageTarget;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleMismatchException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\ExportResult;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Concerns\WritesDocsDirectories;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\NumericKeyRequestInput;
use Tests\Fixtures\OpenApi\ParityUserController;
use Tests\Fixtures\OpenApi\PathBindingController;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;
use Tests\Fixtures\OpenApi\PathExampleController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathKeyedArrayController;
use Tests\Fixtures\OpenApi\PathNumericKeyController;
use Tests\Fixtures\OpenApi\PathParameterExampleController;
use Tests\Fixtures\OpenApi\PathRequestBodyController;
use Tests\Fixtures\OpenApi\PathResponseExampleController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PresenceRequestInput;
use Tests\Fixtures\OpenApi\SignUpRequestInput;
use Tests\Fixtures\Resources\ExampledUserResource;
use Tests\Fixtures\Resources\ListedUserResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Resources\VerifiedUserResource;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * End-to-end tests for the examples of an exported document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleComposer::class)]
#[CoversClass(ExampleGenerator::class)]
#[CoversClass(ExampleValidator::class)]
#[CoversClass(SchemaDocument::class)]
#[CoversClass(Body::class)]
#[CoversClass(ExampleDirectory::class)]
#[CoversClass(DeclaredExample::class)]
#[CoversClass(ExampleFileAudit::class)]
#[CoversClass(PageExample::class)]
#[CoversClass(PageTarget::class)]
final class OpenApiExamplesTest extends TestCase
{
    use ValidatesOpenApiDocuments, WritesDocsDirectories;

    /** The files the sign-in action names */
    private const array SIGN_IN_FILES = [
        'examples/auth/sign-in-password.json' => '{"method": "password", "email": "ada@example.com", "password": "correct-horse"}',
        'examples/auth/sign-in-passkey.json'  => '{"method": "passkey", "challenge": "9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e", "credential": {"id": "cred"}}',
        'examples/auth/sign-in-422.json'      => '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"email": ["Taken."]}}}',
    ];

    /** The files the rejected sign-in action names */
    private const array REJECTED_FILES = [
        'examples/auth/sign-in-422.json'        => '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"email": ["Taken."]}}}',
        'examples/auth/wrong-password-422.json' => '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"password": ["Wrong."]}}}',
        'examples/auth/sign-in-400.json'        => '{"error": {"status": 400, "code": 10100, "detail": "Malformed."}}',
    ];

    /** The files the described sign-in action names */
    private const array DESCRIBED_FILES = [
        'examples/auth/sign-in-password.json'        => '{"method": "password", "email": "ada@example.com", "password": "correct-horse"}',
        'examples/auth/sign-in-passkey.example.json' => '{"summary": "Passkey", "description": "Signs in with a stored passkey.",'
            . ' "value": {"method": "passkey", "challenge": "9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e", "credential": {"id": "cred"}}}',
        'examples/auth/signed-in.example.json'   => '{"summary": "Signed in", "value": {"data": {"status": "signed_in", "token": "t"}}}',
        'examples/auth/sign-in-422.example.json' => '{"summary": "Email taken",'
            . ' "value": {"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"email": ["Taken."]}}}}',
    ];

    /** The rules source behind each request body whose rules its schema fully expresses */
    private const array REQUEST_SOURCES = [
        '/presence' => PresenceRequestInput::class,
        '/numbered' => NumericKeyRequestInput::class,
        '/sign-up'  => SignUpRequestInput::class,
    ];

    /**
     * Set up each test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SchemaCompiler::clearCache();

        Config::set('api-toolkit.resources.resource_map', [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Post::class         => PostResource::class,
            Tag::class          => TagResource::class,
        ]);
    }

    /**
     * Test that every example matches its schema, every JSON request body and
     * success body carries one unless multipart or wholly undocumented, and the
     * document stays valid OpenAPI 3.1.
     *
     * @return void
     */
    public function testEveryRequestAndSuccessBodyCarriesMatchingExamples(): void
    {
        $this->registerRoutes();
        $this->router()->post('upload', [PathRequestBodyController::class, 'upload']);
        $this->router()->get('closure', static fn (): null => null);

        $document = $this->export()->document;
        $decoded  = json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $carrying = [];
        $lacking  = [];

        self::assertIsArray($decoded);

        foreach (Body::in($decoded) as $body) {

            $media = $this->resolveReference($document, '#' . substr($body->schemaPointer(), 0, -strlen('/schema')));

            self::assertIsArray($media);

            if (!isset($media['examples'])) {
                $lacking[] = $body->target;

                continue;
            }

            $carrying[] = $body->target;

            self::assertIsArray($media['examples']);

            foreach ($media['examples'] as $name => $example) {
                $this->assertExampleMatches($document, $body, (string) $name, $example);
            }
        }

        self::assertContains('GET /users response 200', $carrying);
        self::assertContains('POST /presence request body', $carrying);
        self::assertContains('GET /union response 200', $carrying);
        self::assertContains('GET /users/{user} response 404', $carrying);
        self::assertSame([
            'POST /presence response 200',
            'POST /keyed response 201',
            'POST /numbered response 201',
            'POST /sign-up response 200',
            'POST /upload request body',
            'POST /upload response 200',
            'GET /closure response 200',
        ], $lacking);
        $this->assertValidDocument($document);
    }

    /**
     * Test that each generated request example passes the rules it was
     * generated from, for rules the schema fully expresses.
     *
     * @return void
     */
    public function testGeneratedRequestExamplesPassTheirRules(): void
    {
        $this->registerRoutes();

        $document = $this->export()->document;

        foreach (self::REQUEST_SOURCES as $path => $source) {

            $example = $this->examplesOf($document, '/paths/' . str_replace('/', '~1', $path) . '/post/requestBody/content/application~1json')['default'];

            self::assertIsArray($example);

            $checked = Validator::make($example, $source::rules());

            self::assertTrue($checked->passes(), sprintf('The example of %s fails its rules: %s', $path, json_encode($checked->errors()->all(), JSON_THROW_ON_ERROR)));
        }
    }

    /**
     * Test that a rules source's examples are used, a confirmation repeats the
     * field it confirms, a container value is the whole list, and a date
     * renders in the rule's own format.
     *
     * @return void
     */
    public function testRequestExampleUsesTheAuthorValues(): void
    {
        $this->registerRoutes();

        self::assertSame(['default' => [
            'email'                 => 'user@example.com',
            'password'              => 'correct-horse',
            'password_confirmation' => 'correct-horse',
            'code'                  => 'ABC',
            'born_on'               => '01/01/2025',
            'interests'             => [['name' => 'chess'], ['name' => 'go']],
        ]], $this->examplesOf($this->export()->document, '/paths/~1sign-up/post/requestBody/content/application~1json'));
    }

    /**
     * Test that an index's page examples, keyed without spaces beside their
     * titles, hold the records, meta and links of the pages the API serves for
     * their links, and the cursor page's next link reads on.
     *
     * @return void
     */
    public function testPageExamplesMatchTheServedPages(): void
    {
        Config::set('api-toolkit.openapi.servers', [['url' => 'http://localhost']]);

        $this->router()->get('users', [ParityUserController::class, 'index'])->middleware(ParseApiQuery::class);

        foreach (range(1, 5) as $record) {
            User::create(['name' => 'User ' . $record, 'email' => 'user' . $record . '@example.com']);
        }

        $examples = $this->resolveReference($this->export()->document, '#/paths/~1users/get/responses/200/content/application~1json/examples');
        $examples = json_decode(json_encode($examples, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($examples);
        self::assertSame(['LengthAwarePage', 'CursorPage'], array_keys($examples));
        self::assertSame(['Length-aware page', 'Cursor page'], array_column($examples, 'summary'));
        self::assertSame('http://localhost/users?limit=2&page=2', $examples['LengthAwarePage']['value']['links']['self']);

        foreach (array_column($examples, 'value') as $page) {
            $this->assertServedAsShown($page);
        }

        $next = $examples['CursorPage']['value']['links']['next'];

        self::assertIsString($next);
        self::assertSame([5], array_column((array) $this->getJson($next)->assertOk()->json('data'), 'id'));
    }

    /**
     * Test that a two-shape response carries one example per shape.
     *
     * @return void
     */
    public function testTwoShapeResponseCarriesOneExamplePerShape(): void
    {
        $this->registerRoutes();

        self::assertSame([
            'SignedInShape'      => ['data' => ['status' => 'signed_in', 'token' => 'string']],
            'PendingSignInShape' => ['data' => ['status' => 'pending', 'choices' => ['string']]],
        ], $this->examplesOf($this->export()->document, '/paths/~1union/get/responses/200/content/application~1json'));
    }

    /**
     * Test that each resource schema carries one example its schema accepts,
     * the resource each of its single responses holds, its pages holding
     * records of the same fields.
     *
     * @return void
     */
    public function testEachResourceSchemaCarriesOneExampleItsSchemaAccepts(): void
    {
        $this->registerRoutes();

        $document = $this->export()->document;

        foreach (['User', 'Organization', 'Post', 'Tag'] as $name) {

            $examples = $this->resolveReference($document, '#/components/schemas/' . $name . '/examples');

            self::assertIsArray($examples);
            self::assertCount(1, $examples);

            $example = json_decode(json_encode($examples[0], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $result  = $this->validateAgainstExported($document, '/components/schemas/' . $name, $example);

            self::assertTrue($result->isValid(), sprintf('The example of %s does not match its schema: %s', $name, $this->formatErrors($result)));
        }

        $user = $this->resolveReference($document, '#/components/schemas/User/examples/0');
        $user = json_decode(json_encode($user, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['default' => ['data' => $user]], $this->examplesOf($document, '/paths/~1users~1{user}/get/responses/200/content/application~1json'));
        self::assertSame(['default' => ['data' => $user]], $this->examplesOf($document, '/paths/~1users/post/responses/201/content/application~1json'));

        self::assertIsArray($user);

        foreach ($this->examplesOf($document, '/paths/~1users/get/responses/200/content/application~1json') as $page) {
            self::assertIsArray($page);
            self::assertIsArray($page['data']);
            self::assertSame([array_keys($user), array_keys($user)], array_map(static fn (mixed $record): array => array_keys((array) $record), $page['data']));
        }
    }

    /**
     * Test that only resource schemas gain an example, beside the pagination
     * schemas that carry their own.
     *
     * @return void
     */
    public function testOnlyResourceSchemasGainAnExample(): void
    {
        $this->registerRoutes();

        $schemas = $this->export()->document['components']['schemas'];

        self::assertIsArray($schemas);
        self::assertSame(
            ['CursorPaginationLinks', 'CursorPaginationMeta', 'Organization', 'PaginationLinks', 'PaginationMeta', 'Post', 'Tag', 'User'],
            array_keys(array_filter($schemas, static fn (mixed $schema): bool => is_array($schema) && array_key_exists('examples', $schema))),
        );
    }

    /**
     * Test that a resource field's declared example is exported as examples,
     * keeps the type inferred for it, and is used by the response example and
     * the resource schema's example.
     *
     * @return void
     */
    public function testDeclaredResourceExampleKeepsItsTypeAndIsUsed(): void
    {
        Config::set('api-toolkit.resources.resource_map', [User::class => ExampledUserResource::class]);

        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $document = $this->export()->document;

        self::assertSame(
            ['type' => 'string', 'examples' => ['Ada Lovelace']],
            $this->resolveReference($document, '#/components/schemas/ExampledUser/properties/name'),
        );
        self::assertSame(
            ['default' => ['data' => ['_type' => 'exampled_users', 'id' => 42, 'name' => 'Ada Lovelace']]],
            $this->examplesOf($document, '/paths/~1users~1{user}/get/responses/200/content/application~1json'),
        );
        self::assertSame(
            '[{"_type":"exampled_users","id":42,"name":"Ada Lovelace"}]',
            json_encode($this->resolveReference($document, '#/components/schemas/ExampledUser/examples'), JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Test that a list declaring enum items exports each enum's component,
     * though nothing else references it, and is exampled with its declared
     * value or else a list of the enum's first value.
     *
     * @return void
     */
    public function testDeclaredEnumItemsExportTheirComponentsAndExampleTheList(): void
    {
        Config::set('api-toolkit.resources.resource_map', [User::class => ListedUserResource::class]);

        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $document = $this->export()->document;

        self::assertSame(
            ['title' => 'Platform', 'type' => 'string', 'enum' => ['web', 'mobile_app', 'desktop']],
            $this->resolveReference($document, '#/components/schemas/Platform'),
        );
        self::assertSame(['title' => 'User level', 'type' => 'integer', 'enum' => [1, 2, 3]], $this->resolveReference($document, '#/components/schemas/UserLevel'));
        self::assertSame(
            ['default' => ['data' => ['_type' => 'listed_users', 'id' => 1, 'platforms' => ['mobile_app'], 'levels' => [1]]]],
            $this->examplesOf($document, '/paths/~1users~1{user}/get/responses/200/content/application~1json'),
        );
    }

    /**
     * Test that a list example holding a value its enum items refuse fails the
     * export.
     *
     * @return void
     */
    public function testDeclaredListExampleOutsideItsEnumFailsTheExport(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');
        Config::set('api-toolkit.resources.resource_map', [User::class => ListedUserResource::class]);

        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The schema example [0] for #/components/schemas/ListedUser/properties/platforms in the [public] audience'
            . ' does not match its schema at /0: The data should match one item from enum',
        );

        $this->export();
    }

    /**
     * Test that a field declaring an enum type exports the enum's component,
     * though nothing else references it, with its title and descriptions, and
     * is exampled with its declared value or else the enum's first value.
     *
     * @return void
     */
    public function testDeclaredEnumTypeExportsItsComponentAndExamplesTheField(): void
    {
        Config::set('api-toolkit.resources.resource_map', [User::class => VerifiedUserResource::class]);

        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $document = $this->export()->document;

        self::assertSame([
            'title'              => 'Verification method',
            'description'        => 'How a user proves they own an account.',
            'type'               => 'string',
            'enum'               => ['sms', 'email'],
            'x-enumDescriptions' => ['sms' => 'A one-time code sent by **text message**.'],
        ], $this->resolveReference($document, '#/components/schemas/VerificationMethod'));
        self::assertSame(
            ['anyOf' => [['$ref' => '#/components/schemas/VerificationMethod'], ['type' => 'null']], 'examples' => [null]],
            $this->resolveReference($document, '#/components/schemas/VerifiedUser/properties/fallback_verification'),
        );
        self::assertSame(
            ['default' => ['data' => ['_type' => 'verified_users', 'id' => 1, 'verification' => 'sms', 'fallback_verification' => null, 'platform' => 'mobile_app']]],
            $this->examplesOf($document, '/paths/~1users~1{user}/get/responses/200/content/application~1json'),
        );
    }

    /**
     * Test that an example outside its declared enum type fails the export.
     *
     * @return void
     */
    public function testDeclaredExampleOutsideItsEnumTypeFailsTheExport(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');
        Config::set('api-toolkit.resources.resource_map', [User::class => VerifiedUserResource::class]);

        $this->router()->get('users/{user}', [PathFixtureController::class, 'show']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The schema example [0] for #/components/schemas/VerifiedUser/properties/platform in the [public] audience'
            . ' does not match its schema at the root: The data should match one item from enum',
        );

        $this->export();
    }

    /**
     * Test that a required field the exporter finds no value for fails the
     * export with its pointer.
     *
     * @return void
     */
    public function testRequiredFieldWithoutAValueFailsTheExport(): void
    {
        $this->router()->post('codes', [PathExampleController::class, 'redeem']);

        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for POST /codes request body in the [public] audience: none of its values satisfies the schema at'
            . ' #/paths/~1codes/post/requestBody/content/application~1json/schema/properties/code. Give the field a value with fieldExamples() on its rules source.',
        );

        $this->export();
    }

    /**
     * Test that an author example its schema refuses fails the export, naming
     * where it sits.
     *
     * @return void
     */
    public function testInvalidAuthorExampleFailsTheExport(): void
    {
        $this->router()->post('codes', [PathExampleController::class, 'misredeem']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The schema example [0] for #/paths/~1codes/post/requestBody/content/application~1json/schema/properties/code in the [public] audience'
            . ' does not match its schema at the root: The string should match pattern: ^[A-Z]{3}$',
        );

        $this->export();
    }

    /**
     * Test that an author example a narrowed enum field refuses fails the
     * export, though the enum lists it.
     *
     * @return void
     */
    public function testAuthorExampleOutsideANarrowedEnumFailsTheExport(): void
    {
        $this->router()->post('statuses', [PathExampleController::class, 'misstatus']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The schema example [0] for #/paths/~1statuses/post/requestBody/content/application~1json/schema/properties/status in the [public] audience'
            . ' does not match its schema at the root: The data should match one item from enum',
        );

        $this->export();
    }

    /**
     * Test that a shape's declared examples replace its generated one, in
     * declaration order, exported as the files hold them.
     *
     * @return void
     */
    public function testDeclaredExamplesReplaceTheGeneratedOneInOrder(): void
    {
        $this->useDocsDirectory([
            'examples/auth/signed-in.json'  => '{"data": {"status": "signed_in", "token": "eyJhbGciOiJIUzI1NiJ9.e30.sig", "meta": {}}}',
            'examples/auth/remembered.json' => '{"data": {"status": "signed_in", "token": "remembered"}}',
        ]);

        $this->router()->post('sign-in', [PathResponseExampleController::class, 'signIn']);

        $document = $this->export()->document;
        $examples = $this->resolveReference($document, '#/paths/~1sign-in/post/responses/200/content/application~1json/examples');

        self::assertSame(
            '{"signed-in":{"value":{"data":{"status":"signed_in","token":"eyJhbGciOiJIUzI1NiJ9.e30.sig","meta":{}}}},'
            . '"remembered":{"value":{"data":{"status":"signed_in","token":"remembered"}}}}',
            json_encode($examples, JSON_THROW_ON_ERROR),
        );
        $this->assertValidDocument($document);
    }

    /**
     * Test that a union of shapes carries the example declared for each.
     *
     * @return void
     */
    public function testUnionOfShapesCarriesTheDeclaredExampleOfEach(): void
    {
        $this->useDocsDirectory([
            'examples/auth/pending.json'   => '{"data": {"status": "pending", "choices": ["totp"]}}',
            'examples/auth/signed-in.json' => '{"data": {"status": "signed_in", "token": "t"}}',
        ]);

        $this->router()->post('sign-in', [PathResponseExampleController::class, 'challenge']);

        self::assertSame([
            'pending'   => ['data' => ['status' => 'pending', 'choices' => ['totp']]],
            'signed-in' => ['data' => ['status' => 'signed_in', 'token' => 't']],
        ], $this->examplesOf($this->export()->document, '/paths/~1sign-in/post/responses/200/content/application~1json'));
    }

    /**
     * Test that a declared example its schema refuses fails the export, naming
     * the example and where it fails.
     *
     * @return void
     */
    public function testDeclaredExampleItsSchemaRefusesFailsTheExport(): void
    {
        $this->useDocsDirectory([
            'examples/auth/signed-in.json'  => '{"data": {"status": "pending", "token": "t"}}',
            'examples/auth/remembered.json' => '{"data": {"status": "signed_in", "token": "t"}}',
        ]);

        $this->router()->post('sign-in', [PathResponseExampleController::class, 'signIn']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The declared example [signed-in] for POST /sign-in response 200 in the [public] audience does not match its schema'
            . ' at /data/status: The data must match the const value',
        );

        $this->export();
    }

    /**
     * Test that a declared example matching more than one shape of a union
     * fails the export.
     *
     * @return void
     */
    public function testExampleMatchingSeveralShapesFailsTheExport(): void
    {
        $this->useDocsDirectory(['examples/either.json' => '{"data": {"id": 1, "label": "Widget", "status": "signed_in", "token": "t"}}']);

        $this->router()->get('either', [PathResponseExampleController::class, 'ambiguous']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The declared example [either] for GET /either response 200 in the [public] audience does not match its schema'
            . ' at /data: The data should match exactly one schema',
        );

        $this->export();
    }

    /**
     * Test that a body's declared request examples replace its generated one,
     * in declaration order.
     *
     * @return void
     */
    public function testDeclaredRequestExamplesReplaceTheGeneratedOne(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'signIn']);

        $document = $this->export()->document;

        self::assertSame([
            'password' => ['method' => 'password', 'email' => 'ada@example.com', 'password' => 'correct-horse'],
            'passkey'  => ['method' => 'passkey', 'challenge' => '9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e', 'credential' => ['id' => 'cred']],
        ], $this->examplesOf($document, '/paths/~1sign-in/post/requestBody/content/application~1json'));
        $this->assertValidDocument($document);
    }

    /**
     * Test that a declared request example its schema refuses fails the export.
     *
     * @return void
     */
    public function testRequestExampleItsSchemaRefusesFailsTheExport(): void
    {
        $this->useDocsDirectory(['examples/auth/sign-in-passkey.json' => '{"method": "passkey", "email": "ada@example.com"}'] + self::SIGN_IN_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'signIn']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The declared example [passkey] for POST /sign-in request body in the [public] audience does not match its schema'
            . ' at the root: Property \'email\' is not allowed',
        );

        $this->export();
    }

    /**
     * Test that examples read from Example Object files export their summary
     * and description, their value validated against the schema beside it.
     *
     * @return void
     */
    public function testExampleObjectFilesExportTheirSummaries(): void
    {
        $this->useDocsDirectory(self::DESCRIBED_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'describedSignIn']);

        $document  = $this->export()->document;
        $operation = '#/paths/~1sign-in/post';

        self::assertSame(
            [
                'summary'     => 'Passkey',
                'description' => 'Signs in with a stored passkey.',
                'value'       => ['method' => 'passkey', 'challenge' => '9b2f3c1e-4d5a-4b6c-8d7e-0f1a2b3c4d5e', 'credential' => ['id' => 'cred']],
            ],
            $this->decoded($this->resolveReference($document, $operation . '/requestBody/content/application~1json/examples/passkey')),
        );
        self::assertSame(
            ['summary' => 'Signed in', 'value' => ['data' => ['status' => 'signed_in', 'token' => 't']]],
            $this->decoded($this->resolveReference($document, $operation . '/responses/200/content/application~1json/examples/signed-in')),
        );
        self::assertSame('Email taken', $this->resolveReference($document, $operation . '/responses/422/content/application~1json/examples/email-taken/summary'));
        $this->assertValidDocument($document);
    }

    /**
     * Test that an Example Object file whose value its schema refuses fails the
     * export, naming the example.
     *
     * @return void
     */
    public function testExampleObjectValueItsSchemaRefusesFailsTheExport(): void
    {
        $passkey = '{"summary": "Passkey", "value": {"method": "passkey", "email": "ada@example.com"}}';

        $this->useDocsDirectory(['examples/auth/sign-in-passkey.example.json' => $passkey] + self::DESCRIBED_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'describedSignIn']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage(
            'The declared example [passkey] for POST /sign-in request body in the [public] audience does not match its schema'
            . ' at the root: Property \'email\' is not allowed',
        );

        $this->export();
    }

    /**
     * Test that a declared error example its schema refuses fails the export.
     *
     * @return void
     */
    public function testErrorExampleItsSchemaRefusesFailsTheExport(): void
    {
        $error = '{"error": {"status": 422, "code": 10106, "detail": "Invalid.", "meta": {"email": "Taken."}}}';

        $this->useDocsDirectory(['examples/auth/sign-in-422.json' => $error] + self::SIGN_IN_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'signIn']);

        $this->expectException(ExampleMismatchException::class);
        $this->expectExceptionMessage('The declared example [email-taken] for POST /sign-in response 422 in the [public] audience does not match its schema at /error/meta/email');

        $this->export();
    }

    /**
     * Test that a declared error example replaces the shared one on its own
     * operation, which another operation answering the code keeps.
     *
     * @return void
     */
    public function testDeclaredErrorExampleReplacesTheSharedOneOnItsOperationOnly(): void
    {
        $this->useDocsDirectory(self::SIGN_IN_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'signIn']);
        $this->router()->post('sign-up', [PathExampleController::class, 'signUp']);

        $document = $this->export()->document;
        $examples = '/responses/422/content/application~1json/examples';

        self::assertSame(
            ['email-taken' => ['value' => ['error' => ['status' => 422, 'code' => 10106, 'detail' => 'Invalid.', 'meta' => ['email' => ['Taken.']]]]]],
            $this->decoded($this->resolveReference($document, '#/paths/~1sign-in/post' . $examples)),
        );
        self::assertSame(['$ref' => '#/components/examples/Error10106'], $this->resolveReference($document, '#/paths/~1sign-up/post' . $examples . '/Error10106'));
        self::assertNotNull($this->resolveReference($document, '#/components/examples/Error10106'));
        $this->assertValidDocument($document);
    }

    /**
     * Test that several declared examples of one code export under their own
     * names, each validated against its schema.
     *
     * @return void
     */
    public function testSeveralErrorExamplesOfOneCodeExportUnderTheirNames(): void
    {
        $this->useDocsDirectory(self::REJECTED_FILES);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'rejectedSignIn']);

        $document  = $this->export()->document;
        $responses = '#/paths/~1sign-in/post/responses';

        self::assertSame(
            [
                'email-taken'    => ['value' => ['error' => ['status' => 422, 'code' => 10106, 'detail' => 'Invalid.', 'meta' => ['email' => ['Taken.']]]]],
                'wrong-password' => ['value' => ['error' => ['status' => 422, 'code' => 10106, 'detail' => 'Invalid.', 'meta' => ['password' => ['Wrong.']]]]],
            ],
            $this->decoded($this->resolveReference($document, $responses . '/422/content/application~1json/examples')),
        );
        self::assertSame(['malformed'], array_keys((array) $this->resolveReference($document, $responses . '/400/content/application~1json/examples')));
        $this->assertValidDocument($document);
    }

    /**
     * Test that a code every operation gives its own examples keeps its
     * envelope schema without an unused shared example, and that a version
     * removing the declared examples restores the shared one, every reference
     * resolving.
     *
     * @return void
     */
    public function testCodeEveryOperationOverridesKeepsItsEnvelope(): void
    {
        $this->useDocsDirectory(self::REJECTED_FILES);

        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [ScriptedChange::class]]]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: static function (VersionedDocument $document): void {
            $document->removeExamples(PathDeclaredExampleController::class . '@rejectedSignIn');
        }));

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'rejectedSignIn']);

        $current   = $this->export()->document;
        $older     = $this->export('2026-01-01')->document;
        $responses = '#/paths/~1sign-in/post/responses';

        self::assertNotNull($this->resolveReference($current, '#/components/schemas/Error10106'));
        self::assertNull($this->resolveReference($current, '#/components/examples/Error10106'));
        self::assertSame(
            ['Error10106' => ['$ref' => '#/components/examples/Error10106']],
            $this->resolveReference($older, $responses . '/422/content/application~1json/examples'),
        );
        self::assertSame(
            ['Error10100' => ['$ref' => '#/components/examples/Error10100']],
            $this->resolveReference($older, $responses . '/400/content/application~1json/examples'),
        );
        self::assertNotNull($this->resolveReference($older, '#/components/examples/Error10106'));
        self::assertNotNull($this->resolveReference($older, '#/components/schemas/Error10106'));

        foreach ([$current, $older] as $document) {
            $this->assertReferencesResolve($document);
            $this->assertValidDocument($document);
        }
    }

    /**
     * Test that the version negotiation refusals joining a response keep the
     * declared example it carries beside their own.
     *
     * @return void
     */
    public function testNegotiationRefusalsJoinADeclaredErrorExample(): void
    {
        $this->useDocsDirectory(self::REJECTED_FILES);

        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01']]);

        $this->router()->post('sign-in', [PathDeclaredExampleController::class, 'rejectedSignIn'])->middleware('api');

        $document = $this->export('2026-01-01')->document;
        $examples = $this->resolveReference($document, '#/paths/~1sign-in/post/responses/400/content/application~1json/examples');

        self::assertSame(['malformed', 'Error10202', 'Error10203'], array_keys((array) $examples));
        $this->assertReferencesResolve($document);
        $this->assertValidDocument($document);
    }

    /**
     * Test that the shared validation error example carries the field errors
     * its meta schema exemplifies.
     *
     * @return void
     */
    public function testValidationErrorExampleCarriesItsMeta(): void
    {
        $this->router()->post('sign-up', [PathExampleController::class, 'signUp']);

        $document = $this->export()->document;

        self::assertSame(['email' => ['The email field is required.']], $document['components']['examples']['Error10106']['value']['error']['meta']);
        self::assertSame(
            [['email' => ['The email field is required.']]],
            $this->resolveReference($document, '#/components/schemas/Error10106/properties/error/properties/meta/examples'),
        );
    }

    /**
     * Test that an example file no operation names fails the export.
     *
     * @return void
     */
    public function testExampleFileNoOperationNamesFailsTheExport(): void
    {
        $dir = $this->useDocsDirectory(['examples/auth/stale.json' => '{}']);

        $this->router()->get('users', [PathFixtureController::class, 'index']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessage(sprintf('The example file [%s/examples/auth/stale.json] is named by no example declaration in any audience.', $dir));

        $this->export();
    }

    /**
     * Test that a path parameter only an explicit binder resolves exports the
     * example its action declares.
     *
     * @return void
     */
    public function testDeclaredPathParameterExampleIsExported(): void
    {
        $this->router()->bind('blog_post', static fn (string $value): ?Post => Post::query()->find($value));
        $this->router()->get('posts/{blog_post}', [PathParameterExampleController::class, 'post']);

        $document = $this->export()->document;

        self::assertSame(
            [['name' => 'blog_post', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'hello-world']],
            $document['paths']['/posts/{blog_post}']['get']['parameters'],
        );
    }

    /**
     * Test that a path parameter whose pattern no generated value satisfies
     * fails the export, naming the attribute declaring one.
     *
     * @return void
     */
    public function testPathParameterWithoutAValueFailsTheExport(): void
    {
        $this->router()->get('codes/{value}', [PathBindingController::class, 'value'])->where('value', '[A-Z]{3}');

        $this->expectException(ExampleGenerationException::class);
        $this->expectExceptionMessage(
            'The exporter could not generate an example for GET /codes/{value} path parameter value in the [public] audience: none of its values satisfies the schema at'
            . ' #/paths/~1codes~1{value}/get/parameters/0/schema. Declare one with #[PathParameterExample] on the action.',
        );

        $this->export();
    }

    /**
     * Test that the path parameter example of a route another replaces on its
     * path and verb is never read, so it cannot fail the export.
     *
     * @return void
     */
    public function testReplacedRoutesPathParameterExampleIsNeverRead(): void
    {
        RouteFacade::domain('{account}.example.com')->get('documents/{document}', [PathParameterExampleController::class, 'hosted']);
        $this->router()->get('documents/{document}', [PathBindingController::class, 'value']);

        self::assertSame('string', $this->export()->document['paths']['/documents/{document}']['get']['parameters'][0]['example']);
    }

    /**
     * Test that a version narrowing a path parameter regenerates its example
     * from the downgraded schema once its declared examples are removed.
     *
     * @return void
     */
    public function testDowngradedPathParameterGetsARegeneratedExample(): void
    {
        Config::set('api-toolkit.versioning.versions', [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [ScriptedChange::class]]]);

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: static function (VersionedDocument $document): void {

            $operation = PathParameterExampleController::class . '@version';

            $document->operation($operation, static function (array $entry): array {
                $entry['parameters'][0]['schema'] = ['type' => 'string', 'enum' => ['latest']];

                return $entry;
            });
            $document->removeExamples($operation);
        }));

        $this->router()->get('versions/{value}', [PathParameterExampleController::class, 'version'])->where('value', 'v[0-9]+|latest');

        self::assertSame('v2', $this->export()->document['paths']['/versions/{value}']['get']['parameters'][0]['example']);
        self::assertSame('latest', $this->export('2026-01-01')->document['paths']['/versions/{value}']['get']['parameters'][0]['example']);
    }

    /**
     * Register the routes whose bodies take generated examples.
     *
     * @return void
     */
    private function registerRoutes(): void
    {
        $router = $this->router();

        $router->get('users', [PathFixtureController::class, 'index']);
        $router->post('users', [PathFixtureController::class, 'store']);
        $router->get('users/{user}', [PathFixtureController::class, 'show']);
        $router->post('presence', [PathRequestBodyController::class, 'presence']);
        $router->post('keyed', [PathKeyedArrayController::class, 'store']);
        $router->post('numbered', [PathNumericKeyController::class, 'store']);
        $router->post('sign-up', [PathExampleController::class, 'signUp']);
        $router->get('union', [PathResponseSchemaController::class, 'union']);
        $router->get('widgets', [PathResponseSchemaController::class, 'widgets']);
    }

    /**
     * Assert that the API serves a page example's records, meta and links for
     * its own link.
     *
     * @param  mixed  $page
     * @return void
     */
    private function assertServedAsShown(mixed $page): void
    {
        self::assertIsArray($page);
        self::assertIsArray($page['links']);
        self::assertIsArray($page['data']);
        self::assertIsString($page['links']['self']);

        $served = $this->getJson($page['links']['self'])->assertOk();

        self::assertSame($page['meta'], $served->json('meta'));
        self::assertSame($page['links'], $served->json('links'));
        self::assertSame(array_column($page['data'], 'id'), array_column((array) $served->json('data'), 'id'));
    }

    /**
     * Run the export use case against the container-resolved graph, at the API
     * version if any.
     *
     * @param  string|null  $apiVersion
     * @return \SineMacula\ApiToolkit\OpenApi\ExportResult
     */
    private function export(?string $apiVersion = null): ExportResult
    {
        assert($this->app !== null);

        return $this->app->make(ExportOpenApiComponents::class)->export(apiVersion: $apiVersion);
    }

    /**
     * Assert that an example of a body matches the body's schema.
     *
     * @param  array<string, mixed>  $document
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Body  $body
     * @param  string  $name
     * @param  mixed  $example
     * @return void
     */
    private function assertExampleMatches(array $document, Body $body, string $name, mixed $example): void
    {
        self::assertIsArray($example);

        $reference = $example['$ref'] ?? null;
        $example   = is_string($reference) ? $this->resolveReference($document, $reference) : $example;

        self::assertIsArray($example);

        $pointer = implode('/', array_map(rawurlencode(...), explode('/', $body->schemaPointer())));
        $result  = $this->validateAgainstExported($document, $pointer, json_decode(json_encode($example['value'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));

        self::assertTrue($result->isValid(), sprintf('The example [%s] of %s does not match its schema: %s', $name, $body->target, $this->formatErrors($result)));
    }

    /**
     * Read the example values of a media type object, decoded as written.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $media
     * @return array<array-key, mixed>
     */
    private function examplesOf(array $document, string $media): array
    {
        $examples = $this->resolveReference($document, '#' . $media . '/examples');

        self::assertIsArray($examples);

        $values  = array_map(static fn (mixed $example): mixed => is_array($example) ? $example['value'] ?? null : null, $examples);
        $decoded = json_decode(json_encode($values, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Decode an exported node as written, objects as arrays.
     *
     * @param  mixed  $node
     * @return mixed
     */
    private function decoded(mixed $node): mixed
    {
        return json_decode(json_encode($node, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Resolve the application router.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app !== null);

        return $this->app->make(Router::class);
    }
}
