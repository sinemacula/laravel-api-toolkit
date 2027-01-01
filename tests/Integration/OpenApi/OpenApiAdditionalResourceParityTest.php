<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\Metadata\ConfigMetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRouteCollector;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\MemberController;
use Tests\TestCase;

/**
 * Parity test between what the actions serving one model through two resources
 * answer and what their exported operations document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceDiscovery::class)]
#[CoversClass(ConfigMetadataCatalogue::class)]
#[CoversClass(DocumentedRouteCollector::class)]
final class OpenApiAdditionalResourceParityTest extends TestCase
{
    use RegistersApiExceptionHandler, ValidatesOpenApiDocuments;

    /** @var int The key of the seeded member */
    private int $member;

    /**
     * Discover both resources, route their actions and seed a member.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SchemaCompiler::clearCache();

        $this->registerApiExceptionHandler();

        Config::set('api-toolkit.resources.resource_map', []);
        Config::set('api-toolkit.resources.paths', [dirname(__DIR__, 2) . '/Fixtures/Discovery/Additional']);
        Config::set('api-toolkit.openapi.servers', [['url' => 'http://localhost']]);

        app(ResourceDiscovery::class)->merge();

        Route::middleware([ParseApiQuery::class, SubstituteBindings::class])->group(static function (): void {
            Route::get('members', [MemberController::class, 'index']);
            Route::get('member-summaries', [MemberController::class, 'summaries']);
            Route::get('member-summaries/{user}', [MemberController::class, 'summary']);
        });

        $this->member = User::create(['name' => 'Ada', 'email' => 'ada@example.com'])->id;
    }

    /**
     * Tear down each test, clearing the compiled schema cache.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        SchemaCompiler::clearCache();

        parent::tearDown();
    }

    /**
     * Test that the document is valid and each resource has its own component.
     *
     * @return void
     */
    public function testEachResourceHasItsOwnComponent(): void
    {
        $document = $this->exportedDocument();

        $this->assertValidDocument($document);
        $this->assertReferencesResolve($document);

        self::assertSame(['_type', 'id', 'name', 'email'], $this->propertiesOf($document, 'Member'));
        self::assertSame(['_type', 'id', 'name'], $this->propertiesOf($document, 'MemberSummary'));
    }

    /**
     * Provide each listing with its component and the record it answers.
     *
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function listingProvider(): iterable
    {
        yield 'canonical' => ['members', 'Member', ['_type' => 'members', 'name' => 'Ada', 'email' => 'ada@example.com']];
        yield 'additional' => ['member-summaries', 'MemberSummary', ['_type' => 'member_summaries', 'name' => 'Ada']];
    }

    /**
     * Test that a listing answers the component its operation documents.
     *
     * @param  string  $path
     * @param  string  $component
     * @param  array<string, string>  $record
     * @return void
     */
    #[DataProvider('listingProvider')]
    public function testAListingAnswersItsOwnComponent(string $path, string $component, array $record): void
    {
        $document = $this->exportedDocument();
        $response = $this->getJson('/' . $path)->assertOk();
        $items    = '/paths/~1' . $path . '/get/responses/200/content/application~1json/schema';
        $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);

        self::assertEquals([...$record, 'id' => $this->member], $response->json('data.0'));
        self::assertTrue($this->validateAgainstExported($document, $items, $payload)->isValid());
        self::assertContains('#/components/schemas/' . $component, $this->collectReferences($this->resolveReference($document, '#' . $items)));
    }

    /**
     * Test that each listing documents and answers only its own filters.
     *
     * @return void
     */
    public function testEachListingTakesItsOwnFilters(): void
    {
        $document = $this->exportedDocument();
        $query    = '?filters=' . urlencode('{"email":"ada@example.com"}');

        self::assertArrayHasKey('email', (array) $this->resolveReference($document, '#/components/schemas/MemberFilters/properties'));
        self::assertArrayNotHasKey('email', (array) $this->resolveReference($document, '#/components/schemas/MemberSummaryFilters/properties'));

        $this->getJson('/members' . $query)->assertOk();
        $this->getJson('/member-summaries' . $query)->assertUnprocessable();
    }

    /**
     * Test that a single item answers the additional resource it documents.
     *
     * @return void
     */
    public function testAnItemAnswersTheAdditionalResource(): void
    {
        $document = $this->exportedDocument();
        $pointer  = '/paths/~1member-summaries~1%7Buser%7D/get/responses/200/content/application~1json/schema';
        $response = $this->getJson('/member-summaries/' . $this->member)->assertOk();
        $payload  = json_decode((string) $response->baseResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);

        self::assertSame('member_summaries', $response->json('data._type'));
        self::assertTrue($this->validateAgainstExported($document, $pointer, $payload)->isValid());
        self::assertSame(['#/components/schemas/MemberSummary'], $this->collectReferences($this->resolveReference($document, '#' . rawurldecode($pointer))));
    }

    /**
     * List the properties of a component schema.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $component
     * @return list<array-key>
     */
    private function propertiesOf(array $document, string $component): array
    {
        return array_keys((array) $this->resolveReference($document, '#/components/schemas/' . $component . '/properties'));
    }

    /**
     * Export the document the answers are held to.
     *
     * @return array<string, mixed>
     */
    private function exportedDocument(): array
    {
        assert($this->app !== null);

        return $this->app->make(ExportOpenApiComponents::class)->export()->document;
    }
}
