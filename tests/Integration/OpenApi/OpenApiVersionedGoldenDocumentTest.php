<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Console\ExportOpenApiCommand;
use SineMacula\ApiToolkit\Http\Middleware\PreventRequestsDuringMaintenance;
use SineMacula\ApiToolkit\OpenApi\OpenApiAssembler;
use SineMacula\ApiToolkit\Versioning\OpenApi\DocumentVersioner;
use Tests\Concerns\ValidatesOpenApiDocuments;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\ContactController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\Webhooks\UserRenamedWebhook;
use Tests\Fixtures\Resources\FilterableUserResource;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Versioning\DowngradeUserFullName;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\Fixtures\Versioning\StopUserRenamedWebhook;
use Tests\TestCase;

/**
 * Pins the document of each API version a versioned application exports, and
 * the manifest listing them.
 *
 * Run with API_TOOLKIT_UPDATE_GOLDEN=1 to rewrite the golden documents.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExportOpenApiCommand::class)]
#[CoversClass(OpenApiAssembler::class)]
#[CoversClass(DocumentVersioner::class)]
final class OpenApiVersionedGoldenDocumentTest extends TestCase
{
    use ValidatesOpenApiDocuments;

    /** @var string The directory holding the golden documents and manifest */
    private const string GOLDEN = __DIR__ . '/../../Fixtures/OpenApi/Golden/versioned';

    /** @var list<string> The files the export writes, each named as its golden */
    private const array FILES = ['public.2026-01-01.json', 'public.2027-01-01.json', 'manifest.json'];

    /** @var string The directory the export writes to */
    private string $directory;

    /**
     * Configure and route a versioned application whose newest version renames
     * a resource field, removes an operation and stops sending a webhook.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $kernel = app(Kernel::class);

        assert($kernel instanceof HttpKernel);

        // Pin the global stack the maintenance error code is read from
        $kernel->setGlobalMiddleware([PreventRequestsDuringMaintenance::class]);

        Config::set('api-toolkit.resources.resource_map', [
            User::class         => FilterableUserResource::class,
            Post::class         => PostResource::class,
            Organization::class => OrganizationResource::class,
        ]);
        Config::set('api-toolkit.openapi.info', ['title' => 'Example API', 'version' => '1.0.0']);
        Config::set('api-toolkit.openapi.audiences', ['public' => []]);
        Config::set('api-toolkit.versioning.enabled', true);
        Config::set('api-toolkit.versioning.versions', [
            ['date' => '2025-06-01', 'retired' => true],
            ['date' => '2026-01-01', 'deprecated_at' => '2027-01-01', 'sunset_at' => '2027-12-01', 'guide' => 'https://example.com/migrating'],
            ['date' => '2027-01-01', 'changes' => [DowngradeUserFullName::class, RemoveLegacyReports::class, StopUserRenamedWebhook::class]],
        ]);
        Config::set('api-toolkit.openapi.webhooks.classes', [UserRenamedWebhook::class]);
        Config::set('api-toolkit.openapi.tag_groups', ['Reporting' => ['reports'], 'Accounts' => ['FilterableUser', 'Contact']]);

        Route::middleware('api')->group(static function (): void {
            Route::apiResource('users', PathFixtureController::class)->only(['index', 'show', 'store']);
            Route::post('contacts', [ContactController::class, 'store'])->name('contacts.store');
            Route::get('reports/legacy', static fn (): string => 'legacy')->name('reports.legacy');
        });

        Route::get('up', static fn (): string => 'up')->name('up');

        $this->directory = sys_get_temp_dir() . '/api-toolkit-versioned-golden-' . uniqid('', true);
    }

    /**
     * Remove the exported documents and manifest.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        foreach (self::FILES as $file) {
            @unlink($this->directory . '/openapi.' . $file);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * Provide a date before every configured version date and one after them.
     *
     * @return iterable<string, array{string}>
     */
    public static function todayProvider(): iterable
    {
        yield 'before every date' => ['2025-01-01'];
        yield 'after every date' => ['2028-06-01'];
    }

    /**
     * Test that each version's export is valid OpenAPI and, with the manifest,
     * matches its golden file byte for byte, whatever the date.
     *
     * @param  string  $today
     * @return void
     */
    #[DataProvider('todayProvider')]
    public function testExportMatchesTheGoldenDocuments(string $today): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            self::markTestSkipped('The golden documents record the column types the default engine reports.');
        }

        Carbon::setTestNow(Carbon::parse($today, 'UTC'));

        Config::set('api-toolkit.openapi.error_codes', true);
        Config::set('api-toolkit.openapi.api_versions', true);

        $this->exportEveryVersion();

        foreach (self::FILES as $file) {

            $contents = file_get_contents($this->directory . '/openapi.' . $file);

            self::assertIsString($contents);

            if ($file !== 'manifest.json') {
                $this->assertValidExport($file, $contents);
            }

            if (getenv('API_TOOLKIT_UPDATE_GOLDEN') === '1') {
                file_put_contents(self::GOLDEN . '/' . $file, $contents);
            }

            self::assertStringEqualsFile(self::GOLDEN . '/' . $file, $contents, sprintf('The [%s] export differs from its golden file.', $file));
        }
    }

    /**
     * Test that by default each version's export is valid OpenAPI, still
     * negotiated and dated by its version, without the error code or version
     * catalogues.
     *
     * @return void
     */
    public function testDefaultExportOmitsTheCatalogues(): void
    {
        $this->exportEveryVersion();

        foreach (['2026-01-01', '2027-01-01'] as $version) {

            $file     = sprintf('public.%s.json', $version);
            $contents = file_get_contents($this->directory . '/openapi.' . $file);

            self::assertIsString($contents);

            $this->assertValidExport($file, $contents);

            /** @var array{info: array<string, mixed>, paths: array<string, array<string, array{parameters: list<array<string, mixed>>}>>} $document */
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

            self::assertArrayNotHasKey('x-error-codes', $document);
            self::assertArrayNotHasKey('x-api-versions', $document);
            self::assertSame(['title' => 'Example API', 'version' => $version], $document['info']);
            self::assertContains('Api-Version', array_column($document['paths']['/contacts']['post']['parameters'], 'name'));
        }
    }

    /**
     * Export every version's document and the manifest.
     *
     * @return void
     */
    private function exportEveryVersion(): void
    {
        $command = $this->artisan('api-toolkit:export-openapi', ['--all-versions' => true, '--output' => $this->directory . '/openapi.json']);

        assert($command instanceof PendingCommand);

        $command->assertSuccessful()->run();
    }

    /**
     * Assert that an exported document is valid OpenAPI 3.2 whose references
     * all resolve and whose tag hierarchy holds.
     *
     * @param  string  $file
     * @param  string  $contents
     * @return void
     */
    private function assertValidExport(string $file, string $contents): void
    {
        $result = $this->validateJson($contents);

        self::assertTrue($result->isValid(), sprintf('The [%s] export is not valid OpenAPI 3.2: %s', $file, $this->formatErrors($result)));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $this->assertReferencesResolve($decoded);
        $this->assertTagHierarchy($decoded);
    }
}
