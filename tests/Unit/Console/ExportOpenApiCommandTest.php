<?php

declare(strict_types = 1);

namespace Tests\Unit\Console;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Console\ExportOpenApiCommand;
use SineMacula\ApiToolkit\Enums\AudiencePosture;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleGenerationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OperationIdCollisionException;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Versioning\OpenApi\VersionedDocument;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\InternalOnlyTagController;
use Tests\Fixtures\OpenApi\PathExampleController;
use Tests\Fixtures\OpenApi\PathOrganizationController;
use Tests\Fixtures\OpenApi\PathRequestBodyController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\Webhooks\PaymentFailedWebhook;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\QueryableTagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the ExportOpenApiCommand Artisan command.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExportOpenApiCommand::class)]
#[CoversClass(ExportOpenApiComponents::class)]
final class ExportOpenApiCommandTest extends TestCase
{
    /** @var string The console command signature. */
    private const string COMMAND = 'api-toolkit:export-openapi';

    /** @var string The guide to migrating off a deprecated version. */
    private const string GUIDE = 'https://example.com/migrating';

    /** @var string The error printed once nothing was written for an empty audience. */
    private const string NOTHING_WRITTEN_ERROR = 'Nothing was written. Document a route for every exported audience,'
        . ' or pass --allow-empty to write empty documents.';

    /** @var string The temporary output path used for export assertions. */
    private string $outputPath;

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

        $this->outputPath = sys_get_temp_dir() . '/api-toolkit-command-' . uniqid() . '.json';
    }

    /**
     * Tear down each test.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        @unlink($this->outputPath);

        parent::tearDown();
    }

    /**
     * Test that the command exports a non-empty document and reports the
     * operation, resource and error example counts.
     *
     * @return void
     */
    public function testCommandExportsResourcesWithExitZero(): void
    {
        $this->registerResourceMap();
        $this->router()->get('users/{user}', [PathResponseSchemaController::class, 'single']);

        $this->runCommand(['--output' => $this->outputPath])
            ->expectsOutputToContain('Exported 1 operation(s), 2 resource schema(s), 8 query parameter(s), and 2 error example(s)')
            ->assertExitCode(0);

        self::assertFileExists($this->outputPath);

        $contents = file_get_contents($this->outputPath);

        self::assertIsString($contents);
        self::assertNotSame('', $contents);
        self::assertStringContainsString('"openapi"', $contents);
    }

    /**
     * Test that the exported document is pretty-printed with unescaped slashes
     * and ends with a newline.
     *
     * @return void
     */
    public function testCommandWritesPrettyPrintedJson(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->runCommand(['--output' => $this->outputPath])
            ->assertExitCode(0);

        $contents = file_get_contents($this->outputPath);

        self::assertIsString($contents);
        self::assertStringContainsString("\n", $contents);
        self::assertStringEndsWith("\n}\n", $contents);
        self::assertStringContainsString('#/components/schemas/', $contents);
        self::assertStringNotContainsString('#\/components\/schemas\/', $contents);
    }

    /**
     * Test that the command fails and writes nothing when the audience
     * documents no operations.
     *
     * @return void
     */
    public function testCommandFailsWhenTheAudienceDocumentsNoOperations(): void
    {
        $this->registerResourceMap();

        $this->runCommand(['--output' => $this->outputPath])
            ->expectsOutputToContain(self::emptyAudienceError('public'))
            ->expectsOutputToContain(self::NOTHING_WRITTEN_ERROR)
            ->assertExitCode(1);

        self::assertFileDoesNotExist($this->outputPath);
    }

    /**
     * Test that an empty resource map does not block documented non-resource
     * operations.
     *
     * @return void
     */
    public function testCommandExportsNonResourceOperationsWithoutResources(): void
    {
        $this->getConfig()->set('api-toolkit.resources.resource_map', []);

        $router = $this->router();
        $router->post('articles', [PathRequestBodyController::class, 'store']);
        $router->get('widget', [PathResponseSchemaController::class, 'widget']);

        $this->runCommand(['--output' => $this->outputPath])
            ->expectsOutputToContain('Exported 2 operation(s), 0 resource schema(s)')
            ->assertExitCode(0);

        $paths = $this->decodePaths($this->outputPath);

        self::assertArrayHasKey('requestBody', $paths['/articles']['post']);
        self::assertArrayHasKey('get', $paths['/widget']);
    }

    /**
     * Test that --allow-empty writes an empty paths object and warns when
     * nothing is documented.
     *
     * @return void
     */
    public function testCommandAllowEmptyWritesAnEmptyDocument(): void
    {
        $this->registerResourceMap();

        $this->runCommand(['--output' => $this->outputPath, '--allow-empty' => true])
            ->expectsOutputToContain(sprintf(
                'The [public] audience documents no operations; wrote an empty document to %s.',
                $this->outputPath,
            ))
            ->doesntExpectOutputToContain('Nothing was written')
            ->doesntExpectOutputToContain('Exported')
            ->assertExitCode(0);

        self::assertSame([], $this->decodePaths($this->outputPath));
    }

    /**
     * Test that --allow-empty leaves an export that documents operations
     * unchanged.
     *
     * @return void
     */
    public function testCommandAllowEmptyLeavesANonEmptyExportUnchanged(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->runCommand(['--output' => $this->outputPath, '--allow-empty' => true])
            ->expectsOutputToContain('Exported 1 operation(s), 0 resource schema(s)')
            ->doesntExpectOutputToContain('documents no operations')
            ->assertExitCode(0);

        self::assertArrayHasKey('/widget', $this->decodePaths($this->outputPath));
    }

    /**
     * Test that an audience documenting only webhooks is written without
     * --allow-empty, its header components left out of the query parameters.
     *
     * @return void
     */
    public function testCommandWritesAnAudienceDocumentingOnlyWebhooks(): void
    {
        $this->registerResourceMap();

        $this->getConfig()->set('api-toolkit.openapi.webhooks.classes', [PaymentFailedWebhook::class]);
        $this->getConfig()->set('api-toolkit.openapi.webhooks.headers', ['Webhook-Id' => []]);

        $this->runCommand(['--output' => $this->outputPath])
            ->expectsOutputToContain('Exported 1 operation(s), 0 resource schema(s), 8 query parameter(s)')
            ->assertExitCode(0);

        self::assertSame([], $this->decodePaths($this->outputPath));
    }

    /**
     * Test that the command falls back to the configured default output path.
     *
     * @return void
     */
    public function testCommandUsesConfiguredDefaultOutputPath(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->getConfig()->set('api-toolkit.openapi.output', $this->outputPath);

        $this->runCommand()
            ->assertExitCode(0);

        self::assertFileExists($this->outputPath);
    }

    /**
     * Test that an empty configured output path fails naming the setting,
     * rather than writing somewhere else.
     *
     * @return void
     */
    public function testCommandFailsWhenTheConfiguredOutputIsEmpty(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->getConfig()->set('api-toolkit.openapi.output', '');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The api-toolkit.openapi.output setting must be a non-empty string; [\'\'] given.');

        $this->runCommand()->run();
    }

    /**
     * Test that a document-write failure propagates rather than reporting
     * success.
     *
     * @return void
     */
    public function testCommandSurfacesDocumentWriteFailure(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        assert($this->app instanceof Application);

        $this->app->instance(DocumentWriter::class, new class implements DocumentWriter {
            /**
             * Persist every serialized document at its path, as one batch.
             *
             * @param  array<string, string>  $documents
             * @return void
             *
             * @throws \RuntimeException
             */
            #[\Override]
            public function write(array $documents): void
            {
                throw new \RuntimeException('Unable to write the OpenAPI document.');
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to write the OpenAPI document.');

        Artisan::call(self::COMMAND, ['--output' => $this->outputPath]);
    }

    /**
     * Test that the command prints the no-database notice and still exports
     * without a connection.
     *
     * @return void
     */
    public function testCommandPrintsNoticeAndExportsWhenNoDatabaseConnection(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        // An unconfigured connection fails the probe; restored before teardown
        $this->getConfig()->set('database.default', 'nonexistent');

        $notice = 'No database connection - field types and nullability are inferred from declared casts only; run against a database for the most accurate output.';

        try {
            $this->runCommand(['--output' => $this->outputPath])
                ->expectsOutputToContain($notice)
                ->assertExitCode(0);
        } finally {
            $this->getConfig()->set('database.default', 'testing');
        }

        self::assertFileExists($this->outputPath);
    }

    /**
     * Test that the command does not print the no-database notice with a live
     * connection.
     *
     * @return void
     */
    public function testCommandDoesNotPrintNoticeWhenDatabaseConnectionIsAvailable(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->runCommand(['--output' => $this->outputPath])
            ->doesntExpectOutputToContain('No database connection')
            ->assertExitCode(0);
    }

    /**
     * Test that an unknown audience fails with a clear error, writing nothing.
     *
     * @return void
     */
    public function testCommandFailsOnUnknownAudience(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->runCommand(['--output' => $this->outputPath, '--audience' => 'nonexistent'])
            ->expectsOutputToContain('Unknown audience [nonexistent]')
            ->assertExitCode(1);

        self::assertFileDoesNotExist($this->outputPath);
    }

    /**
     * Test that a configured named audience is exported to the resolved output
     * path.
     *
     * @return void
     */
    public function testCommandExportsNamedAudience(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();

        $this->runCommand(['--output' => $this->outputPath, '--audience' => 'public'])
            ->expectsOutputToContain('for the public audience')
            ->assertExitCode(0);

        self::assertFileExists($this->outputPath);
    }

    /**
     * Test that --all writes one file per audience, with the audience name
     * before the extension.
     *
     * @return void
     */
    public function testCommandAllFlagWritesOneFilePerAudience(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = substr($base, 0, -strlen('.json')) . '.public.json';
        $internal = substr($base, 0, -strlen('.json')) . '.internal.json';

        try {

            $this->runCommand(['--output' => $base, '--all' => true])
                ->assertExitCode(0);

            self::assertFileExists($public);
            self::assertFileExists($internal);
            self::assertFileDoesNotExist($base);

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that --all hands every audience's document to the writer in one
     * batch, so the writer can stage all of them before replacing any.
     *
     * @return void
     */
    public function testCommandAllFlagWritesEveryAudienceInOneBatch(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $writer = new class implements DocumentWriter {
            /** @var list<array<string, string>> The documents of each write. */
            public array $writes = [];

            /**
             * Record the documents, then fail as a full disk would.
             *
             * @param  array<string, string>  $documents
             * @return void
             *
             * @throws \RuntimeException
             */
            #[\Override]
            public function write(array $documents): void
            {
                $this->writes[] = $documents;

                throw new \RuntimeException('No space left on device.');
            }
        };

        assert($this->app instanceof Application);

        $this->app->instance(DocumentWriter::class, $writer);

        $base = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No space left on device.');

        try {
            Artisan::call(self::COMMAND, ['--output' => $base . '.json', '--all' => true]);
        } finally {
            self::assertCount(1, $writer->writes);
            self::assertSame([$base . '.public.json', $base . '.internal.json'], array_keys($writer->writes[0]));
            self::assertStringContainsString('"openapi"', $writer->writes[0][$base . '.internal.json']);
        }
    }

    /**
     * Test that --all reports each audience's counts from its own written
     * document.
     *
     * @return void
     */
    public function testCommandAllFlagReportsTheCountsOfEachWrittenDocument(): void
    {
        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Tag::class          => QueryableTagResource::class,
        ]);
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $this->router()->get('organizations', [PathOrganizationController::class, 'index']);
        $this->router()->get('tags', [InternalOnlyTagController::class, 'index']);

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = substr($base, 0, -strlen('.json')) . '.public.json';
        $internal = substr($base, 0, -strlen('.json')) . '.internal.json';

        try {

            $this->runCommand(['--output' => $base, '--all' => true])
                ->expectsOutputToContain('Exported 1 operation(s), 1 resource schema(s)')
                ->expectsOutputToContain('Exported 2 operation(s), 2 resource schema(s)')
                ->doesntExpectOutputToContain('3 resource schema(s)')
                ->assertExitCode(0);

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that an output path without an extension takes the audience name as
     * a suffix.
     *
     * @return void
     */
    public function testCommandAllFlagSuffixesAnExtensionlessOutputPath(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $base     = sys_get_temp_dir() . '/' . uniqid('api-toolkit-noext-');
        $public   = $base . '.public';
        $internal = $base . '.internal';

        try {

            $this->runCommand(['--output' => $base, '--all' => true])
                ->assertExitCode(0);

            self::assertFileExists($public);
            self::assertFileExists($internal);
            self::assertFileDoesNotExist($base);

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that --all writes no document when any audience documents nothing.
     *
     * @return void
     */
    public function testCommandAllFlagFailsAndWritesNothingWhenAnAudienceIsEmpty(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();
        $this->registerPublicAndAllowlistAudiences();

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = substr($base, 0, -strlen('.json')) . '.public.json';
        $internal = substr($base, 0, -strlen('.json')) . '.internal.json';

        try {

            $this->runCommand(['--output' => $base, '--all' => true])
                ->expectsOutputToContain(self::emptyAudienceError('internal'))
                ->doesntExpectOutputToContain(self::emptyAudienceError('public'))
                ->expectsOutputToContain(self::NOTHING_WRITTEN_ERROR)
                ->assertExitCode(1);

            self::assertFileDoesNotExist($public);
            self::assertFileDoesNotExist($internal);

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that --all reports every audience that documents no operations.
     *
     * @return void
     */
    public function testCommandAllFlagReportsEveryEmptyAudience(): void
    {
        $this->registerResourceMap();
        $this->registerPublicAndAllowlistAudiences();

        $base = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';

        $this->runCommand(['--output' => $base, '--all' => true])
            ->expectsOutputToContain(self::emptyAudienceError('public'))
            ->expectsOutputToContain(self::emptyAudienceError('internal'))
            ->assertExitCode(1);

        self::assertFileDoesNotExist(substr($base, 0, -strlen('.json')) . '.public.json');
        self::assertFileDoesNotExist(substr($base, 0, -strlen('.json')) . '.internal.json');
    }

    /**
     * Test that --all with --allow-empty writes every audience, warning for the
     * empty one.
     *
     * @return void
     */
    public function testCommandAllFlagWithAllowEmptyWritesEveryAudience(): void
    {
        $this->registerResourceMap();
        $this->registerDocumentedRoute();
        $this->registerPublicAndAllowlistAudiences();

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = substr($base, 0, -strlen('.json')) . '.public.json';
        $internal = substr($base, 0, -strlen('.json')) . '.internal.json';

        try {

            $this->runCommand(['--output' => $base, '--all' => true, '--allow-empty' => true])
                ->expectsOutputToContain('Exported 1 operation(s), 0 resource schema(s)')
                ->expectsOutputToContain('The [internal] audience documents no operations; wrote an empty document')
                ->doesntExpectOutputToContain('The [public] audience documents no operations')
                ->assertExitCode(0);

            self::assertArrayHasKey('/widget', $this->decodePaths($public));
            self::assertSame([], $this->decodePaths($internal));

        } finally {
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that --all fails on an operationId claimed in two audiences, writing
     * no document.
     *
     * @return void
     */
    public function testCommandAllFlagFailsOnAnOperationIdCollisionAndWritesNothing(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.operation_ids', true);
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => [],
        ]);

        $this->router()->get('a', static fn (): null => null)->name('duplicate')->notDocumentedIn('internal'); // @phpstan-ignore method.notFound
        $this->router()->get('b', static fn (): null => null)->name('duplicate')->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $base     = sys_get_temp_dir() . '/api-toolkit-all-' . uniqid('', true) . '.json';
        $public   = substr($base, 0, -strlen('.json')) . '.public.json';
        $internal = substr($base, 0, -strlen('.json')) . '.internal.json';

        $this->expectException(OperationIdCollisionException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            'The operationId "duplicate" is claimed by both [GET /a (Closure)] and [GET /b (Closure)].'
                . ' Ids must be unique across every audience: name the routes apart, or declare distinct #[Operation] ids on separate controller actions.',
            '/',
        ) . '$/');

        try {
            $this->runCommand(['--output' => $base, '--all' => true])->run();
        } finally {
            self::assertFileDoesNotExist($public);
            self::assertFileDoesNotExist($internal);
            @unlink($public);
            @unlink($internal);
        }
    }

    /**
     * Test that a body left without an example for an undocumented value is
     * reported while the document is still written.
     *
     * @return void
     */
    public function testCommandReportsEachBodyLeftWithoutAnExample(): void
    {
        $this->router()->get('opaque', [PathExampleController::class, 'opaque']);

        $this->runCommand(['--output' => $this->outputPath])
            ->expectsOutputToContain(
                'No example for GET /opaque response 200 in the [public] audience: the value at'
                . ' #/components/schemas/UndocumentedFieldShape/properties/meta is undocumented.',
            )
            ->assertExitCode(0);

        self::assertFileExists($this->outputPath);
    }

    /**
     * Test that an example the exporter cannot generate fails the export and
     * writes nothing.
     *
     * @return void
     */
    public function testCommandFailsAndWritesNothingWhenAnExampleCannotBeGenerated(): void
    {
        $this->router()->post('codes', [PathExampleController::class, 'redeem']);

        $this->expectException(ExampleGenerationException::class);

        try {
            $this->runCommand(['--output' => $this->outputPath])->run();
        } finally {
            self::assertFileDoesNotExist($this->outputPath);
        }
    }

    /**
     * Test that a versioned export naming no version defaults to the newest one
     * not retired, staged or not, written to the output path and named in the
     * report.
     *
     * @return void
     */
    public function testVersionedExportDefaultsToTheNewestUnretiredVersion(): void
    {
        $this->publishVersions();
        $this->registerDocumentedRoute();

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'openapi.json'])
            ->expectsOutputToContain('for the public audience at API version [2028-01-01] to openapi.json.')
            ->doesntExpectOutputToContain('Wrote the manifest')
            ->assertExitCode(0);
        $this->runCommand(['--output' => 'openapi.json', '--api-version' => ''])->assertExitCode(0);

        self::assertSame(['openapi.json'], array_keys($writer->writes[0]));
        self::assertSame('2028-01-01', $this->decode($writer->writes[0]['openapi.json'])['info']['version']);
        self::assertSame('2028-01-01', $this->decode($writer->writes[1]['openapi.json'])['info']['version']);
    }

    /**
     * Test that a versioned export naming no version passes over a newer
     * retired version, whose changes still downgrade the version exported.
     *
     * @return void
     */
    public function testVersionedExportDefaultPassesOverANewerRetiredVersion(): void
    {
        $this->publishVersions([['date' => '2026-01-01'], ['date' => '2027-01-01', 'retired' => true, 'changes' => [ScriptedChange::class]]]);
        $this->registerDocumentedRoute();

        $this->app?->instance(ScriptedChange::class, new ScriptedChange(onDocument: static function (VersionedDocument $document): void {
            $document->operation(PathResponseSchemaController::class . '@widget', static fn (array $operation): array => ['summary' => 'Fetch the widget.'] + $operation);
        }));

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'openapi.json'])->assertExitCode(0);

        $document = $this->decode($writer->writes[0]['openapi.json']);

        self::assertSame('2026-01-01', $document['info']['version']);
        self::assertSame('Fetch the widget.', $document['paths']['/widget']['get']['summary']);
    }

    /**
     * Test that a named API version is exported, a staged one included.
     *
     * @return void
     */
    public function testNamedApiVersionIsExported(): void
    {
        $this->publishVersions();
        $this->registerDocumentedRoute();

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'openapi.json', '--api-version' => '2028-01-01'])->assertExitCode(0);
        $this->runCommand(['--output' => 'openapi.json', '--api-version' => '2026-01-01'])->assertExitCode(0);

        self::assertSame('2028-01-01', $this->decode($writer->writes[0]['openapi.json'])['info']['version']);
        self::assertSame('2026-01-01', $this->decode($writer->writes[1]['openapi.json'])['info']['version']);
    }

    /**
     * Test that a retired or unknown API version is refused, naming the ones
     * that can be exported, and nothing is written.
     *
     * @return void
     */
    public function testApiVersionThatCannotBeExportedIsRefused(): void
    {
        $this->publishVersions();
        $this->registerDocumentedRoute();

        $writer = $this->recordWrites();

        foreach (['2025-06-01', '2024-01-01'] as $version) {
            $this->runCommand(['--output' => 'openapi.json', '--api-version' => $version])
                ->expectsOutputToContain(sprintf('No API version to export as [%s]. Exportable versions: 2026-01-01, 2027-01-01, 2028-01-01.', $version))
                ->assertExitCode(1);
        }

        self::assertSame([], $writer->writes);
    }

    /**
     * Test that an export naming no version is refused while every version is
     * retired or none is published, as is an export of every version.
     *
     * @return void
     */
    public function testExportWithoutAnExportableVersionIsRefused(): void
    {
        $this->publishVersions([['date' => '2026-01-01', 'retired' => true], ['date' => '2028-01-01', 'retired' => true]]);
        $this->registerDocumentedRoute();

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'openapi.json'])
            ->expectsOutputToContain('No API version to export. Exportable versions: (none).')
            ->assertExitCode(1);
        $this->runCommand(['--output' => 'openapi.json', '--all-versions' => true])
            ->expectsOutputToContain('No API version to export. Exportable versions: (none).')
            ->assertExitCode(1);

        $this->getConfig()->set('api-toolkit.versioning.versions', []);

        $this->runCommand(['--output' => 'openapi.json'])
            ->expectsOutputToContain('No API version to export. Exportable versions: (none).')
            ->assertExitCode(1);

        self::assertSame([], $writer->writes);
    }

    /**
     * Test that every API version not retired is exported for every audience,
     * each to its own path, beside a manifest of the documents and audiences.
     *
     * @return void
     */
    public function testAllVersionsWritesEveryDocumentWithAManifest(): void
    {
        $this->publishVersions();
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'docs/openapi.json', '--all' => true, '--all-versions' => true])
            ->expectsOutputToContain('for the internal audience at API version [2028-01-01] to docs/openapi.internal.2028-01-01.json.')
            ->expectsOutputToContain('Wrote the manifest of 6 document(s) to docs/openapi.manifest.json.')
            ->assertExitCode(0);

        self::assertCount(1, $writer->writes);
        self::assertSame([
            'docs/openapi.public.2026-01-01.json',
            'docs/openapi.public.2027-01-01.json',
            'docs/openapi.public.2028-01-01.json',
            'docs/openapi.internal.2026-01-01.json',
            'docs/openapi.internal.2027-01-01.json',
            'docs/openapi.internal.2028-01-01.json',
            'docs/openapi.manifest.json',
        ], array_keys($writer->writes[0]));
        self::assertSame('2027-01-01', $this->decode($writer->writes[0]['docs/openapi.internal.2027-01-01.json'])['info']['version']);

        $deprecated = ['2027-01-01', '2027-12-01', self::GUIDE];

        self::assertSame(['audiences' => ['public', 'internal'], 'documents' => [
            self::manifestDocument('public', '2026-01-01', ...$deprecated),
            self::manifestDocument('public', '2027-01-01'),
            self::manifestDocument('public', '2028-01-01'),
            self::manifestDocument('internal', '2026-01-01', ...$deprecated),
            self::manifestDocument('internal', '2027-01-01'),
            self::manifestDocument('internal', '2028-01-01'),
        ]], $this->decode($writer->writes[0]['docs/openapi.manifest.json']));
        self::assertStringEndsWith("}\n", $writer->writes[0]['docs/openapi.manifest.json']);
    }

    /**
     * Test that the documents and manifest an export writes are the same on
     * either side of a version's deprecation date and of a staged version's
     * date, and past a sunset date.
     *
     * @return void
     */
    public function testExportIsIndependentOfTheDate(): void
    {
        $this->publishVersions([
            ['date' => '2025-06-01', 'retired' => true],
            ['date' => '2026-01-01', 'deprecated_at' => '2026-09-01', 'sunset_at' => '2027-06-01', 'guide' => self::GUIDE],
            ['date' => '2027-03-01'],
        ]);
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $writer = $this->recordWrites();
        $clocks = ['2026-08-31 23:59:59', '2026-09-01 00:00:00', '2027-02-28 23:59:59', '2027-03-01 00:00:00', '2027-06-01 00:00:00'];
        $writes = [];
        $runs   = 0;

        foreach ($clocks as $clock) {

            Carbon::setTestNow(Carbon::parse($clock, 'UTC'));

            foreach ([['--all' => true, '--all-versions' => true], ['--all' => true], []] as $options) {
                $this->runCommand(['--output' => 'openapi.json', ...$options])->assertExitCode(0);

                self::assertCount(++$runs, $writer->writes);
            }

            $writes[$clock] = array_slice($writer->writes, -3);
        }

        [$all, $audiences, $default] = $writes[$clocks[0]];

        self::assertSame(array_fill_keys($clocks, $writes[$clocks[0]]), $writes);
        self::assertSame('2027-03-01', $this->decode($default['openapi.json'])['info']['version']);
        self::assertSame(['openapi.public.2027-03-01.json', 'openapi.internal.2027-03-01.json'], array_keys($audiences));
        self::assertSame(['audiences' => ['public', 'internal'], 'documents' => [
            self::manifestDocument('public', '2026-01-01', '2026-09-01', '2027-06-01', self::GUIDE),
            self::manifestDocument('public', '2027-03-01'),
            self::manifestDocument('internal', '2026-01-01', '2026-09-01', '2027-06-01', self::GUIDE),
            self::manifestDocument('internal', '2027-03-01'),
        ]], $this->decode($all['openapi.manifest.json']));
    }

    /**
     * Test that every audience at one API version is written to paths naming
     * both, with no manifest, and every version of one audience to paths and a
     * manifest naming it alone.
     *
     * @return void
     */
    public function testVersionedPathsNameTheAudienceAndVersion(): void
    {
        $this->publishVersions([['date' => '2026-01-01']]);
        $this->registerDocumentedRoute();
        $this->getConfig()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);

        $writer = $this->recordWrites();

        $this->runCommand(['--output' => 'openapi', '--all' => true])->assertExitCode(0);
        $this->runCommand(['--output' => 'openapi.json', '--audience' => 'internal', '--all-versions' => true])->assertExitCode(0);

        self::assertSame(['openapi.public.2026-01-01', 'openapi.internal.2026-01-01'], array_keys($writer->writes[0]));
        self::assertSame(['openapi.internal.2026-01-01.json', 'openapi.manifest.json'], array_keys($writer->writes[1]));
        self::assertSame(['internal'], $this->decode($writer->writes[1]['openapi.manifest.json'])['audiences']);
    }

    /**
     * Test that an export documenting no operations at an API version names the
     * version it is at.
     *
     * @return void
     */
    public function testEmptyVersionedExportNamesItsVersion(): void
    {
        $this->publishVersions();
        $this->registerPublicAndAllowlistAudiences();
        $this->registerDocumentedRoute();
        $this->recordWrites();

        $this->runCommand(['--output' => 'openapi.json', '--all' => true])
            ->expectsOutputToContain('The [internal] audience at API version [2028-01-01] documents no operations; no route reaches it')
            ->assertExitCode(1);

        $this->runCommand(['--output' => 'openapi.json', '--all' => true, '--allow-empty' => true])
            ->expectsOutputToContain('The [internal] audience at API version [2028-01-01] documents no operations; wrote an empty document to openapi.internal.2028-01-01.json.')
            ->assertExitCode(0);
    }

    /**
     * Test that the API version options are refused while versioning is
     * disabled, and nothing is written.
     *
     * @return void
     */
    public function testApiVersionOptionsAreRefusedWhileVersioningIsDisabled(): void
    {
        $this->registerDocumentedRoute();

        $writer = $this->recordWrites();

        foreach ([['--api-version' => '2026-01-01'], ['--all-versions' => true]] as $option) {
            $this->runCommand(['--output' => 'openapi.json', ...$option])
                ->expectsOutputToContain('API versioning is disabled; enable api-toolkit.versioning.enabled to export a version.')
                ->doesntExpectOutputToContain('No API version to export')
                ->assertExitCode(1);
        }

        self::assertSame([], $writer->writes);
    }

    /**
     * Run the export command, returning the pending command for assertions.
     *
     * @param  array<string, mixed>  $arguments
     * @return \Illuminate\Testing\PendingCommand
     */
    private function runCommand(array $arguments = []): PendingCommand
    {
        $command = $this->artisan(self::COMMAND, $arguments);

        assert($command instanceof PendingCommand);

        return $command;
    }

    /**
     * Enable versioning over the given versions, by default a retired one, one
     * with a deprecation and sunset date and two more.
     *
     * @param  list<array<string, mixed>>  $versions
     * @return void
     */
    private function publishVersions(array $versions = []): void
    {
        $this->getConfig()->set('api-toolkit.versioning.enabled', true);
        $this->getConfig()->set('api-toolkit.versioning.versions', $versions ?: [
            ['date' => '2025-06-01', 'retired' => true],
            ['date' => '2026-01-01', 'deprecated_at' => '2027-01-01', 'sunset_at' => '2027-12-01', 'guide' => self::GUIDE],
            ['date' => '2027-01-01'],
            ['date' => '2028-01-01'],
        ]);
    }

    /**
     * Build a manifest's entry for the document of an audience at a version.
     *
     * @param  string  $audience
     * @param  string  $version
     * @param  string|null  $deprecatedAt
     * @param  string|null  $sunsetAt
     * @param  string|null  $guide
     * @return array<string, mixed>
     */
    private static function manifestDocument(string $audience, string $version, ?string $deprecatedAt = null, ?string $sunsetAt = null, ?string $guide = null): array
    {
        return [
            'audience'      => $audience,
            'version'       => $version,
            'path'          => sprintf('openapi.%s.%s.json', $audience, $version),
            'deprecated_at' => $deprecatedAt,
            'sunset_at'     => $sunsetAt,
            'retired'       => false,
            'guide'         => $guide,
        ];
    }

    /**
     * Bind a writer recording the documents of each write in place of the
     * filesystem.
     *
     * @return object{writes: list<array<string, string>>}
     */
    private function recordWrites(): object
    {
        $writer = new class implements DocumentWriter {
            /** @var list<array<string, string>> The documents of each write. */
            public array $writes = [];

            /**
             * Record the documents.
             *
             * @param  array<string, string>  $documents
             * @return void
             */
            #[\Override]
            public function write(array $documents): void
            {
                $this->writes[] = $documents;
            }
        };

        assert($this->app instanceof Application);

        $this->app->instance(DocumentWriter::class, $writer);

        return $writer;
    }

    /**
     * Decode a written document or manifest.
     *
     * @param  string  $contents
     * @return array<string, mixed>
     */
    private function decode(string $contents): array
    {
        /** @var array<string, mixed> */
        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Register the fixture resource map on the config repository.
     *
     * @return void
     */
    private function registerResourceMap(): void
    {
        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
        ]);
    }

    /**
     * Register a documented non-resource route on the application router.
     *
     * @return void
     */
    private function registerDocumentedRoute(): void
    {
        $this->router()->get('widget', [PathResponseSchemaController::class, 'widget']);
    }

    /**
     * Declare a blocklist public audience and an allowlist internal audience no
     * route opts into.
     *
     * @return void
     */
    private function registerPublicAndAllowlistAudiences(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.audiences', [
            'public'   => [],
            'internal' => ['posture' => AudiencePosture::ALLOWLIST->value],
        ]);
    }

    /**
     * Build the error printed for an audience that documents no operations.
     *
     * @param  string  $audience
     * @return string
     */
    private static function emptyAudienceError(string $audience): string
    {
        return sprintf(
            'The [%s] audience documents no operations; no route reaches it after the namespace exclusions and its posture.',
            $audience,
        );
    }

    /**
     * Decode the paths object of a written document.
     *
     * @param  string  $path
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function decodePaths(string $path): array
    {
        $contents = file_get_contents($path);

        self::assertIsString($contents);

        /** @var array{paths: array<string, array<string, array<string, mixed>>>} $document */
        $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $document['paths'];
    }

    /**
     * Resolve the application router.
     *
     * @return \Illuminate\Routing\Router
     */
    private function router(): Router
    {
        assert($this->app instanceof Application);

        return $this->app->make(Router::class);
    }

    /**
     * Get the config repository instance.
     *
     * @return \Illuminate\Contracts\Config\Repository
     */
    private function getConfig(): ConfigRepository
    {
        assert($this->app instanceof Application);

        /** @var \Illuminate\Config\Repository */
        return $this->app->make('config');
    }
}
