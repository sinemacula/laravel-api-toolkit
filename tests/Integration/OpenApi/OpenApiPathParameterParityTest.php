<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Builder\PathParameterBuilder;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\Resolution\RouteKeySchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\RoutePatternTranslator;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Enums\DocumentFormat;
use Tests\Fixtures\Models\Ticket;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Models\Voucher;
use Tests\Fixtures\OpenApi\PathBindingController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\Resources\ExampledUserResource;
use Tests\Fixtures\Resources\GradedTicketResource;
use Tests\TestCase;

/**
 * Parity test between each exported path parameter schema and the router.
 *
 * A value the schema accepts must dispatch, and a value it rejects must not.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(PathParameterBuilder::class)]
#[CoversClass(RoutePatternTranslator::class)]
#[CoversClass(RouteKeySchemaResolver::class)]
final class OpenApiPathParameterParityTest extends TestCase
{
    use ValidatesOpenApiDocuments;

    /** The paths whose example reaches the action, leaving out a key cast to a pure enum, which exports a plain string */
    private const array EXAMPLED_PATHS = [
        '/uuids/{value}',
        '/numbers/{value}',
        '/numbered/{value}',
        '/states/{value}',
        '/codes/{value}',
        '/ulids/{value}',
        '/statuses/{status}',
        '/tickets/{ticket}',
        '/vouchers/{voucher}',
        '/users/{user}',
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

        assert($this->app !== null);

        $this->app->make(Router::class)->group(['middleware' => SubstituteBindings::class], static function (Router $router): void {
            $router->get('uuids/{value}', [PathBindingController::class, 'value'])->whereUuid('value');
            $router->get('numbers/{value}', [PathBindingController::class, 'value'])->whereNumber('value');
            $router->get('states/{value}', [PathBindingController::class, 'value'])->whereIn('value', ['draft', 'published']);
            $router->get('codes/{value}', [PathBindingController::class, 'value'])->whereAlpha('value');
            $router->get('numbered/{value}', [PathBindingController::class, 'value'])->where('value', 'me|[0-9]+');
            $router->get('statuses/{status}', [PathBindingController::class, 'status']);
            $router->get('tickets/{ticket}', [PathBindingController::class, 'ticket']);
            $router->get('formats/{ticket:format}', [PathBindingController::class, 'ticket']);
            $router->get('ulids/{value}', [PathBindingController::class, 'value'])->whereUlid('value');
            $router->get('vouchers/{voucher}', [PathBindingController::class, 'voucher']);
            $router->get('users/{user}', [PathBindingController::class, 'user']);
        });
    }

    /**
     * Provide each constrained or enum-bound path with a value the schema
     * accepts and one it rejects.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function derivationProvider(): iterable
    {
        yield 'whereUuid' => ['/uuids/{value}', '0b5c7a3e-9f1d-4c2b-8e6a-1d2f3a4b5c6d', '0b5c7a3e9f1d4c2b8e6a1d2f3a4b5c6d'];
        yield 'whereNumber' => ['/numbers/{value}', '42', '-1'];
        yield 'whereIn' => ['/states/{value}', 'published', 'archived'];
        yield 'whereAlpha' => ['/codes/{value}', 'abc', 'abc1'];
        yield 'whereNumber or a literal' => ['/numbered/{value}', '42', 'you'];
        yield 'a literal or whereNumber' => ['/numbered/{value}', 'me', '-1'];
        yield 'string-backed enum' => ['/statuses/{status}', 'active', 'unknown'];
    }

    /**
     * Test that the schema and the router agree on each derivation.
     *
     * @param  string  $path
     * @param  string  $accepted
     * @param  string  $rejected
     * @return void
     */
    #[DataProvider('derivationProvider')]
    public function testSchemaAndRouterAgree(string $path, string $accepted, string $rejected): void
    {
        self::assertTrue($this->isAcceptedBySchema($path, $accepted));
        $this->get($this->uri($path, $accepted))->assertOk()->assertContent($accepted);

        self::assertFalse($this->isAcceptedBySchema($path, $rejected));
        $this->get($this->uri($path, $rejected))->assertNotFound();
    }

    /**
     * Test that a UUID-keyed model and the router agree on syntax.
     *
     * @return void
     */
    public function testUuidKeyedModelAndRouterAgree(): void
    {
        $ticket = Ticket::create(['code' => 'A1']);

        self::assertTrue($this->isAcceptedBySchema('/tickets/{ticket}', $ticket->id));
        $this->get('/tickets/' . $ticket->id)->assertOk()->assertContent($ticket->id);

        self::assertFalse($this->isAcceptedBySchema('/tickets/{ticket}', 'A1'));
        $this->get('/tickets/A1')->assertNotFound();
    }

    /**
     * Test that a model-bound parameter an explicit binder also resolves `me`
     * for keeps the key's schema and example beside the alias, and that the
     * schema and the router agree on both.
     *
     * @return void
     */
    public function testAliasedBindingKeepsTheKeySchemaAndExample(): void
    {
        assert($this->app !== null);

        $router = $this->app->make(Router::class);
        $uuid   = '[\da-fA-F]{8}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{12}';

        $router->bind('ticket', static fn (string $value): Ticket => Ticket::query()->where($value === 'me' ? 'code' : 'id', $value === 'me' ? 'ME' : $value)->firstOrFail());
        $router->get('aliased/{ticket}', [PathBindingController::class, 'ticket'])->where('ticket', 'me|' . $uuid)->middleware(SubstituteBindings::class);

        $mine     = Ticket::create(['code' => 'ME']);
        $other    = Ticket::create(['code' => 'A1']);
        $document = $this->export();

        $schema = ['anyOf' => [['type' => 'string', 'format' => 'uuid'], ['type' => 'string', 'enum' => ['me']]]];

        self::assertSame($schema, $document['paths']['/aliased/{ticket}']['get']['parameters'][0]['schema']);
        self::assertTrue(Str::isUuid((string) $this->exampleOf($document, '/aliased/{ticket}')));

        self::assertTrue($this->isAcceptedBySchema('/aliased/{ticket}', 'me'));
        $this->get('/aliased/me')->assertOk()->assertContent($mine->id);

        self::assertTrue($this->isAcceptedBySchema('/aliased/{ticket}', $other->id));
        $this->get('/aliased/' . $other->id)->assertOk()->assertContent($other->id);

        self::assertFalse($this->isAcceptedBySchema('/aliased/{ticket}', 'you'));
        $this->get('/aliased/you')->assertNotFound();
    }

    /**
     * Test that a valid but missing UUID is not found, as a matter of existence
     * rather than syntax.
     *
     * @return void
     */
    public function testValidButMissingUuidIsNotFound(): void
    {
        $missing = (string) Str::uuid();

        self::assertTrue($this->isAcceptedBySchema('/tickets/{ticket}', $missing));
        $this->get('/tickets/' . $missing)->assertNotFound();
    }

    /**
     * Test that a key cast to a pure enum accepts the stored case name the
     * binding query matches.
     *
     * @return void
     */
    public function testPureEnumKeyAcceptsTheStoredCaseName(): void
    {
        $ticket = Ticket::create(['code' => 'A1', 'format' => DocumentFormat::PDF]);

        self::assertTrue($this->isAcceptedBySchema('/formats/{ticket}', 'PDF'));
        $this->get('/formats/PDF')->assertOk()->assertContent($ticket->id);
    }

    /**
     * Test that every operation's URL built from its path parameter examples
     * reaches its action once a record is seeded under each bound model's
     * example key.
     *
     * @return void
     */
    public function testExampleUrlsReachTheirAction(): void
    {
        $document = $this->export();

        Ticket::query()->forceCreate(['id' => $this->exampleOf($document, '/tickets/{ticket}'), 'code' => 'A1']);
        Voucher::query()->forceCreate(['id' => $this->exampleOf($document, '/vouchers/{voucher}')]);
        User::query()->forceCreate(['id' => $this->exampleOf($document, '/users/{user}'), 'name' => 'Ada', 'email' => 'ada@example.com']);

        foreach (self::EXAMPLED_PATHS as $path) {
            $this->get($this->uri($path, (string) $this->exampleOf($document, $path)))->assertOk();
        }
    }

    /**
     * Test that a model-bound parameter takes the example its key field
     * declares, the key the resource's own example holds.
     *
     * @return void
     */
    public function testKeyFieldExampleIsThePathExample(): void
    {
        assert($this->app !== null);

        Config::set('api-toolkit.resources.resource_map', [User::class => ExampledUserResource::class]);

        $this->app->make(Router::class)->get('users', [PathFixtureController::class, 'index']);

        $document = $this->export();
        $resource = $document['components']['schemas']['ExampledUser']['examples'][0];

        assert($resource instanceof \stdClass);

        self::assertSame(42, $this->exampleOf($document, '/users/{user}'));
        self::assertSame(42, $resource->id);
    }

    /**
     * Test that a key whose resource field declares an enum type accepts the
     * enum's values, as the binding query matches them.
     *
     * @return void
     */
    public function testKeyDeclaringAnEnumTypeAndRouterAgree(): void
    {
        assert($this->app !== null);

        Config::set('api-toolkit.resources.resource_map', [Ticket::class => GradedTicketResource::class]);

        $this->app->make(Router::class)->get('grades/{ticket:grade}', [PathBindingController::class, 'ticket'])->middleware(SubstituteBindings::class);

        $ticket = Ticket::create(['code' => 'A1', 'grade' => 'high']);

        self::assertTrue($this->isAcceptedBySchema('/grades/{ticket}', 'high'));
        $this->get('/grades/high')->assertOk()->assertContent($ticket->id);

        self::assertFalse($this->isAcceptedBySchema('/grades/{ticket}', 'urgent'));
        $this->get('/grades/urgent')->assertNotFound();
    }

    /**
     * Define the database migrations, adding the tickets table.
     *
     * @return void
     */
    #[\Override]
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::dropIfExists('tickets');
        Schema::create('tickets', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code');
            $table->string('priority')->nullable();
            $table->string('format')->nullable();
            $table->string('grade')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('vouchers');
        Schema::create('vouchers', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->timestamps();
        });
    }

    /**
     * Export the document.
     *
     * @return array<string, mixed>
     */
    private function export(): array
    {
        assert($this->app !== null);

        return $this->app->make(ExportOpenApiComponents::class)->export()->document;
    }

    /**
     * Read the example of the one path parameter of a path's read operation.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $path
     * @return int|string
     */
    private function exampleOf(array $document, string $path): int|string
    {
        $example = $document['paths'][$path]['get']['parameters'][0]['example'];

        assert(is_int($example) || is_string($example));

        return $example;
    }

    /**
     * Determine whether the path's exported parameter schema accepts a value.
     *
     * A digit string is also read as the number a client sends.
     *
     * @param  string  $path
     * @param  string  $value
     * @return bool
     */
    private function isAcceptedBySchema(string $path, string $value): bool
    {
        assert($this->app !== null);

        $document = $this->export();
        $pointer  = '/paths/' . rawurlencode(str_replace('/', '~1', $path)) . '/get/parameters/0/schema';
        $number   = preg_match('/^-?[0-9]+$/', $value) === 1;

        return $this->validateAgainstExported($document, $pointer, $value)->isValid()
            || ($number && $this->validateAgainstExported($document, $pointer, (int) $value)->isValid());
    }

    /**
     * Fill the path template's one parameter with a value.
     *
     * @param  string  $path
     * @param  string  $value
     * @return string
     */
    private function uri(string $path, string $value): string
    {
        return (string) preg_replace('/\{[^}]+\}/', $value, $path);
    }
}
