<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\ValidationResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Actors\ActorUser;
use Tests\Fixtures\Controllers\ArticleController;
use Tests\Fixtures\Models\Article;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\ParityProfileController;
use Tests\Fixtures\OpenApi\ParityRequestBodyController;
use Tests\Fixtures\Policies\ArticlePolicy;
use Tests\Fixtures\Resources\TaggedArticleResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Round-trip test sending each documented request body through its route.
 *
 * A body the exported schema accepts must be accepted by the route, and one it
 * refuses must be refused with the error the operation documents.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequestBodyResolver::class)]
#[CoversClass(RulesToSchemaTranslator::class)]
#[CoversClass(ExampleGenerator::class)]
final class OpenApiRequestBodyParityTest extends TestCase
{
    use RegistersApiExceptionHandler, ValidatesOpenApiDocuments;

    /** @var array<string, mixed> The exported default audience, as a client reads it */
    private array $document;

    /** @var \Tests\Fixtures\Actors\ActorUser The caller, who authors the routed article */
    private ActorUser $author;

    /** @var array<string, string> The concrete URI of each documented path */
    private array $uris = [];

    /**
     * Route every request body source and seed the rows its rules read.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerApiExceptionHandler();

        Config::set('api-toolkit.resources.resource_map', [
            Article::class => TaggedArticleResource::class,
            User::class    => UserResource::class,
            Tag::class     => TagResource::class,
        ]);

        Gate::policy(Article::class, ArticlePolicy::class);

        Route::post('plain', [ParityRequestBodyController::class, 'plain']);
        Route::post('payload', [ParityRequestBodyController::class, 'payload']);
        Route::post('form-request', [ParityRequestBodyController::class, 'formRequest']);
        Route::post('attribute', [ParityRequestBodyController::class, 'attribute']);
        Route::post('sign-in', [ParityRequestBodyController::class, 'signIn']);
        Route::post('subscribe', [ParityRequestBodyController::class, 'subscribe']);
        Route::post('narrowed', [ParityRequestBodyController::class, 'narrowed']);
        Route::post('retyped', [ParityRequestBodyController::class, 'retyped']);
        Route::post('defaults', [ParityRequestBodyController::class, 'defaults']);
        Route::post('endpoints', [ParityRequestBodyController::class, 'endpoint']);
        Route::post('required-keys', [ParityRequestBodyController::class, 'requiredKeys']);
        Route::put('users/{user}', [ParityProfileController::class, 'update']);
        Route::post('users/{user}/avatar', [ParityProfileController::class, 'avatar']);
        Route::apiResource('articles', ArticleController::class)->middleware([ParseApiQuery::class, 'auth', SubstituteBindings::class]);

        $this->document = $this->export();
        $this->author   = ActorUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);

        // The routed user holds the documented email; only ignore() admits it
        $profile = $this->examplesOf('PUT', '/users/{user}');
        $user    = User::create(['name' => 'Bob', 'email' => reset($profile)['email'] ?? null]);
        $article = Article::create(['user_id' => $this->author->id, 'title' => 'Title', 'slug' => 'existing', 'body' => 'Body', 'summary' => 'Summary']);

        Tag::create(['name' => 'news']);

        $this->uris = [
            '/users/{user}'        => '/users/' . $user->id,
            '/users/{user}/avatar' => '/users/' . $user->id . '/avatar',
            '/articles/{article}'  => '/articles/' . $article->id,
        ];
    }

    /**
     * Provide each JSON request body by its method and path.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function documentedBodyProvider(): iterable
    {
        foreach (self::refusedBodyProvider() as $name => [$method, $path]) {
            yield $name => [$method, $path];
        }
    }

    /**
     * Test that every documented example of a JSON request body is accepted by
     * its route.
     *
     * @param  string  $method
     * @param  string  $path
     * @return void
     */
    #[DataProvider('documentedBodyProvider')]
    public function testDocumentedExamplesAreAcceptedByTheRoute(string $method, string $path): void
    {
        foreach ($this->examplesOf($method, $path) as $name => $body) {
            $this->assertAcceptedAsDocumented($method, $path, $name, $body);
        }
    }

    /**
     * Test that every documented example reduced to the fields its schema
     * requires of it is accepted by its route.
     *
     * @param  string  $method
     * @param  string  $path
     * @return void
     */
    #[DataProvider('documentedBodyProvider')]
    public function testExamplesReducedToTheirRequiredFieldsAreAcceptedByTheRoute(string $method, string $path): void
    {
        foreach ($this->examplesOf($method, $path) as $name => $body) {
            $this->assertAcceptedAsDocumented($method, $path, $name . ' reduced to its required fields', Arr::only($body, $this->requiredOf($method, $path, $body)));
        }
    }

    /**
     * Provide each JSON request body by its method, path and a body its schema
     * refuses.
     *
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function refusedBodyProvider(): iterable
    {
        yield 'plain input' => ['POST', '/plain', []];
        yield 'payload' => ['POST', '/payload', []];
        yield 'payload with defaults' => ['POST', '/defaults', ['name' => 'Name', 'retry_limit' => 0]];
        yield 'form request' => ['POST', '/form-request', []];
        yield 'request schema directive' => ['POST', '/attribute', []];
        yield 'conditional presence' => ['POST', '/sign-in', ['method' => 'passkey']];
        yield 'conditional presence rule objects' => ['POST', '/subscribe', ['newsletter' => true, 'country' => 'GB', 'name' => null]];
        yield 'narrowed enum' => ['POST', '/narrowed', ['status' => 'banned']];
        yield 'retyped enum' => ['POST', '/retyped', ['level' => 2]];
        yield 'rule object describing its schema' => ['POST', '/endpoints', ['endpoint' => 'http://example.com']];
        yield 'required array keys' => ['POST', '/required-keys', ['labels' => ['en' => 'Name'], 'address' => ['line_1' => '1 High Street']]];
        yield 'form request preparing its input against the route' => ['PUT', '/users/{user}', []];
        yield 'resource store payload' => ['POST', '/articles', []];
        yield 'resource replace payload' => ['PUT', '/articles/{article}', ['status' => 'archived']];
        yield 'resource patch payload' => ['PATCH', '/articles/{article}', ['tags' => 'news']];
    }

    /**
     * Test that a body the documented schema refuses is refused by the route
     * with the documented error.
     *
     * @param  string  $method
     * @param  string  $path
     * @param  array<string, mixed>  $body
     * @return void
     */
    #[DataProvider('refusedBodyProvider')]
    public function testBodyTheSchemaRefusesIsRefusedAsDocumented(string $method, string $path, array $body): void
    {
        self::assertFalse($this->validateBody($method, $path, $body)->isValid(), 'The documented schema must refuse the body.');

        $response = $this->actingAs($this->author)->json($method, $this->uriOf($path), $body);

        $this->assertRefusedAsDocumented($method, $path, $response);
    }

    /**
     * Provide bodies of enum fields whose type rules accept only some of the
     * enum's values, with whether both the schema and the route accept each.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function retypedEnumBodyProvider(): iterable
    {
        yield 'string form' => [['level' => '2'], true];
        yield 'boolean zero' => [['level' => '2', 'flag' => 0], true];
        yield 'boolean one' => [['level' => '2', 'flag' => 1], true];
        yield 'null pure enum' => [['level' => '2', 'platform' => null], true];
        yield 'integer form' => [['level' => 2], false];
        yield 'no such value' => [['level' => '9'], false];
        yield 'non-boolean value' => [['level' => '2', 'flag' => -3], false];
        yield 'pure enum name' => [['level' => '2', 'platform' => 'desktop'], false];
        yield 'integer pure enum' => [['level' => '2', 'platform' => 1], false];
    }

    /**
     * Test that the schema and the route reach the same verdict on each body of
     * enum fields whose type rules accept only some of the enum's values.
     *
     * @param  array<string, mixed>  $body
     * @param  bool  $accepted
     * @return void
     */
    #[DataProvider('retypedEnumBodyProvider')]
    public function testRetypedEnumBodiesMeetTheRoute(array $body, bool $accepted): void
    {
        if ($accepted) {
            $this->assertAcceptedAsDocumented('POST', '/retyped', 'retyped enum', $body);

            return;
        }

        self::assertFalse($this->validateBody('POST', '/retyped', $body)->isValid(), 'The documented schema must refuse the body.');

        $this->assertRefusedAsDocumented('POST', '/retyped', $this->actingAs($this->author)->json('POST', '/retyped', $body));
    }

    /**
     * Test that a payload sent without its optional fields holds the default
     * each one documents, and that no default is documented for a field
     * defaulting to null or always required.
     *
     * @return void
     */
    public function testOmittedFieldTakesItsExportedDefault(): void
    {
        assert($this->app !== null);

        // Read before encoding, so an object default stays apart from a list
        $schema = Arr::get($this->app->make(ExportOpenApiComponents::class)->export()->document, 'paths./defaults.post.requestBody.content.application/json.schema');

        self::assertIsArray($schema);
        self::assertIsArray($schema['properties']);

        /** @var array<string, array<string, mixed>> $defaults */
        $defaults = array_filter($schema['properties'], static fn (mixed $property): bool => is_array($property) && array_key_exists('default', $property));

        self::assertSame(['notify', 'retry_limit', 'magnitude', 'platform', 'labels'], array_keys($defaults));

        foreach ($this->examplesOf('POST', '/defaults') as $body) {

            $sent = Arr::only($body, $this->requiredOf('POST', '/defaults', $body));

            self::assertSame([], array_intersect(array_keys($sent), array_keys($defaults)));

            $held = json_decode((string) $this->postJson('/defaults', $sent)->assertOk()->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);

            self::assertInstanceOf(\stdClass::class, $held);

            foreach ($defaults as $key => $property) {
                self::assertSame(
                    json_encode($property['default'], JSON_THROW_ON_ERROR),
                    json_encode(get_object_vars($held)[$key] ?? null, JSON_THROW_ON_ERROR),
                    sprintf('The omitted field [%s] must hold its documented default.', $key),
                );
            }
        }
    }

    /**
     * Test that an upload is documented as multipart form data, accepted with
     * its file, and refused as documented without it.
     *
     * @return void
     */
    public function testMultipartUploadIsAcceptedWithItsFileAndRefusedAsDocumentedWithout(): void
    {
        $media = $this->requestMedia('POST', '/users/{user}/avatar');

        self::assertSame(['multipart/form-data'], array_keys($media));

        $server = ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_ACCEPT' => 'application/json'];

        $this->call('POST', $this->uriOf('/users/{user}/avatar'), [], [], ['avatar' => UploadedFile::fake()->image('avatar.png')], $server)->assertSuccessful();

        $this->assertRefusedAsDocumented('POST', '/users/{user}/avatar', $this->call('POST', $this->uriOf('/users/{user}/avatar'), [], [], [], $server));
    }

    /**
     * Assert the documented schema accepts the body and so does the route.
     *
     * @param  string  $method
     * @param  string  $path
     * @param  string  $label
     * @param  array<array-key, mixed>  $body
     * @return void
     */
    private function assertAcceptedAsDocumented(string $method, string $path, string $label, array $body): void
    {
        $result = $this->validateBody($method, $path, $body);

        self::assertTrue($result->isValid(), sprintf('The body [%s] of %s %s must match its schema: %s', $label, $method, $path, $this->formatErrors($result)));

        $response = $this->actingAs($this->author)->json($method, $this->uriOf($path), $body)->baseResponse;

        self::assertTrue($response->isSuccessful(), sprintf(
            'The documented body [%s] of %s %s is refused with %d: %s',
            $label,
            $method,
            $path,
            $response->getStatusCode(),
            $response->getContent(),
        ));
    }

    /**
     * Assert the response is the validation failure the operation documents, in
     * a body its 422 schema accepts.
     *
     * @param  string  $method
     * @param  string  $path
     * @param  \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     * @return void
     */
    private function assertRefusedAsDocumented(string $method, string $path, TestResponse $response): void
    {
        $response->assertUnprocessable();
        $response->assertJsonPath('error.code', 10106);

        $pointer  = $this->operationPointer($method, $path) . '/responses/422/content/application~1json';
        $examples = $this->resolveReference($this->document, '#' . $pointer . '/examples');

        self::assertIsArray($examples);
        self::assertSame(['$ref' => '#/components/examples/Error10106'], $examples['Error10106'] ?? null);
        self::assertSame(
            Arr::except((array) $this->resolveReference($this->document, '#/components/examples/Error10106/value/error'), ['meta']),
            Arr::only((array) $response->json('error'), ['status', 'code', 'title', 'detail']),
        );

        $body   = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $result = $this->validateAgainstExported($this->document, $this->uriPointer($pointer . '/schema'), $body);

        self::assertTrue($result->isValid(), 'The refusal must validate against its documented schema: ' . $this->formatErrors($result));
    }

    /**
     * Read the fields the operation's JSON request schema requires of a body,
     * with those the branch each of its conditions takes requires.
     *
     * @param  string  $method
     * @param  string  $path
     * @param  array<array-key, mixed>  $body
     * @return list<string>
     */
    private function requiredOf(string $method, string $path, array $body): array
    {
        $pointer = $this->requestSchemaPointer($method, $path);
        $schema  = $this->resolveReference($this->document, '#' . $pointer);

        self::assertIsArray($schema);

        $parts    = [$pointer => $schema];
        $required = (array) ($schema['required'] ?? []);
        $json     = json_decode(json_encode((object) $body, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        foreach ((array) ($schema['allOf'] ?? []) as $index => $part) {
            $parts[$pointer . '/allOf/' . $index] = (array) $part;
        }

        foreach ($parts as $at => $part) {

            if (!isset($part['if'])) {
                continue;
            }

            $branch   = $this->validateAgainstExported($this->document, $this->uriPointer($at . '/if'), $json)->isValid() ? 'then' : 'else';
            $required = [...$required, ...(array) ($part[$branch]['required'] ?? [])];
        }

        return array_values(array_filter($required, is_string(...)));
    }

    /**
     * Validate a body against the operation's documented JSON request schema.
     *
     * @param  string  $method
     * @param  string  $path
     * @param  array<array-key, mixed>  $body
     * @return \Opis\JsonSchema\ValidationResult
     */
    private function validateBody(string $method, string $path, array $body): ValidationResult
    {
        $json = json_decode(json_encode((object) $body, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        return $this->validateAgainstExported($this->document, $this->uriPointer($this->requestSchemaPointer($method, $path)), $json);
    }

    /**
     * Export the default audience as a client reads it.
     *
     * @return array<string, mixed>
     */
    private function export(): array
    {
        assert($this->app !== null);

        $document = json_decode(json_encode($this->app->make(ExportOpenApiComponents::class)->export()->document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($document);

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * Read the documented examples of the operation's JSON request body, by
     * name.
     *
     * @param  string  $method
     * @param  string  $path
     * @return non-empty-array<string, array<array-key, mixed>>
     */
    private function examplesOf(string $method, string $path): array
    {
        $examples = $this->requestMedia($method, $path)['application/json']['examples'] ?? [];

        self::assertIsArray($examples);
        self::assertNotEmpty($examples, sprintf('%s %s documents no request example.', $method, $path));

        return array_map(static fn (mixed $example): array => (array) (is_array($example) ? $example['value'] : null), $examples);
    }

    /**
     * Read the content of the operation's request body, keyed by media type.
     *
     * @param  string  $method
     * @param  string  $path
     * @return array<string, mixed>
     */
    private function requestMedia(string $method, string $path): array
    {
        $content = $this->resolveReference($this->document, '#' . $this->operationPointer($method, $path) . '/requestBody/content');

        self::assertIsArray($content, sprintf('%s %s documents no request body.', $method, $path));

        /** @var array<string, mixed> $content */
        return $content;
    }

    /**
     * Build the JSON pointer of an operation.
     *
     * @param  string  $method
     * @param  string  $path
     * @return string
     */
    private function operationPointer(string $method, string $path): string
    {
        return sprintf('/paths/%s/%s', str_replace('/', '~1', $path), strtolower($method));
    }

    /**
     * Build the JSON pointer of an operation's JSON request schema.
     *
     * @param  string  $method
     * @param  string  $path
     * @return string
     */
    private function requestSchemaPointer(string $method, string $path): string
    {
        return $this->operationPointer($method, $path) . '/requestBody/content/application~1json/schema';
    }

    /**
     * Percent-encode each segment of a JSON pointer for use in a URI fragment.
     *
     * @param  string  $pointer
     * @return string
     */
    private function uriPointer(string $pointer): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $pointer)));
    }

    /**
     * Resolve the concrete URI a documented path is requested at.
     *
     * @param  string  $path
     * @return string
     */
    private function uriOf(string $path): string
    {
        return $this->uris[$path] ?? $path;
    }
}
