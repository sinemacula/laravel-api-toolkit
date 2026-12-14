<?php

declare(strict_types = 1);

namespace Tests\Unit\Console;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Console\GenerateDocsCommand;
use SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter;
use SineMacula\ApiToolkit\OpenApi\Docs\AudienceQuerySurfaceCollector;
use SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Fixtures\Enums\SerialisedStatus;
use Tests\Fixtures\Models\Organization;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\InternalOnlyTagController;
use Tests\Fixtures\OpenApi\PathFixtureController;
use Tests\Fixtures\OpenApi\PathOrganizationController;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\QueryableTagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the GenerateDocsCommand Artisan command.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(GenerateDocsCommand::class)]
#[CoversClass(ReferencedEnumCollector::class)]
#[CoversClass(AudienceQuerySurfaceCollector::class)]
final class GenerateDocsCommandTest extends TestCase
{
    /** @var string The console command signature. */
    private const string COMMAND = 'api-toolkit:docs:generate';

    /** @var string The generated error catalogue path. */
    private string $errorFile;

    /** @var string The generated enum reference path. */
    private string $enumFile;

    /** @var string The generated query surface reference path. */
    private string $surfaceFile;

    /** @var string The temporary docs directory. */
    private string $docsDir;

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

        $this->docsDir     = sys_get_temp_dir() . '/api-toolkit-docs-' . uniqid('', true);
        $this->errorFile   = $this->docsDir . '/40-error-catalogue.md';
        $this->enumFile    = $this->enumPath('public');
        $this->surfaceFile = $this->surfacePath('public');

        $this->getConfig()->set('api-toolkit.openapi.docs_path', $this->docsDir);
        $this->getConfig()->set('api-toolkit.openapi.generated_guides', ['error_catalogue', 'enum_reference', 'query_surface']);
        $this->registerResourceMap();
        $this->registerRoutes();
    }

    /**
     * Tear down each test, removing the temporary docs directory.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDirectory($this->docsDir);

        parent::tearDown();
    }

    /**
     * Test that the command writes every section file into the docs directory.
     *
     * @return void
     */
    public function testCommandWritesEverySectionFileWithExitZero(): void
    {
        $this->runCommand()->assertExitCode(0);

        self::assertFileExists($this->errorFile);
        self::assertFileExists($this->enumFile);
        self::assertFileExists($this->surfaceFile);
    }

    /**
     * Test that the generated error catalogue file is well-formed Markdown.
     *
     * @return void
     */
    public function testGeneratedErrorCatalogueIsWellFormed(): void
    {
        $this->runCommand()->assertExitCode(0);

        $contents = (string) file_get_contents($this->errorFile);

        self::assertStringStartsWith('<!-- This file is auto-generated.', $contents);
        self::assertStringContainsString("\n# Error Catalogue\n", $contents);
        self::assertStringContainsString("| Name | Code | HTTP | Description |\n| --- | --- | --- | --- |\n", $contents);
        self::assertStringContainsString('| Unknown Error | `10001` | `500` |', $contents);
        self::assertStringContainsString('| Method Not Allowed | `10104` | `405` |', $contents);
        self::assertStringContainsString('| HTTP Error | `10113` | `500` |', $contents);
    }

    /**
     * Test that the generated enum reference file is well-formed Markdown.
     *
     * @return void
     */
    public function testGeneratedEnumReferenceIsWellFormed(): void
    {
        $this->runCommand()->assertExitCode(0);

        $contents = (string) file_get_contents($this->enumFile);

        self::assertStringStartsWith('<!-- This file is auto-generated.', $contents);
        self::assertStringContainsString("\n# Enum Reference\n", $contents);
    }

    /**
     * Test that the enum reference is written per audience, holding only the
     * enums its document references, and none is shared.
     *
     * @return void
     */
    public function testEnumReferenceIsWrittenPerAudienceAndCarriesOnlyItsEnums(): void
    {
        $this->registerTwoAudiences();

        $this->router()->get('serialised/{status}', static fn (SerialisedStatus $status): string => $status->value)->notDocumentedIn('public'); // @phpstan-ignore method.notFound

        $this->runCommand()->assertExitCode(0);

        $public   = (string) file_get_contents($this->enumPath('public'));
        $internal = (string) file_get_contents($this->enumPath('internal'));

        self::assertStringContainsString("\n### UserStatus\n", $public);
        self::assertStringNotContainsString('SerialisedStatus', $public);

        self::assertStringContainsString("\n### UserStatus\n", $internal);
        self::assertStringContainsString("\n### SerialisedStatus\n", $internal);

        self::assertFileDoesNotExist($this->docsDir . '/50-enum-reference.md');
    }

    /**
     * Test that the query surface reference names the mapped resources, request
     * bounds and over-budget shape.
     *
     * @return void
     */
    public function testGeneratedQuerySurfaceReferenceIsWellFormed(): void
    {
        $this->runCommand()->assertExitCode(0);

        $contents = (string) file_get_contents($this->surfaceFile);

        self::assertStringStartsWith('<!-- This file is auto-generated.', $contents);
        self::assertStringContainsString("\n# Query Surface Reference\n", $contents);
        self::assertStringContainsString('| `max_nodes` | 100 |', $contents);
        self::assertStringContainsString('| Shortest word, in characters | 3 |', $contents);
        self::assertStringContainsString('"reason": "max_in_items",', $contents);
        self::assertStringContainsString('| `email` | `email` | `exact` |', $contents);
        self::assertStringContainsString('Traversable relations: `organization` (Organization), `posts` (Post).', $contents);
    }

    /**
     * Test that a second run produces byte-identical files.
     *
     * @return void
     */
    public function testSecondRunProducesByteIdenticalFiles(): void
    {
        $this->runCommand()->assertExitCode(0);

        $errorFirst   = (string) file_get_contents($this->errorFile);
        $enumFirst    = (string) file_get_contents($this->enumFile);
        $surfaceFirst = (string) file_get_contents($this->surfaceFile);

        SchemaCompiler::clearCache();

        $this->runCommand()->assertExitCode(0);

        self::assertSame($errorFirst, (string) file_get_contents($this->errorFile));
        self::assertSame($enumFirst, (string) file_get_contents($this->enumFile));
        self::assertSame($surfaceFirst, (string) file_get_contents($this->surfaceFile));
    }

    /**
     * Test that the command reports each written path.
     *
     * @return void
     */
    public function testCommandReportsWrittenPaths(): void
    {
        $this->runCommand()
            ->expectsOutputToContain('40-error-catalogue.md')
            ->expectsOutputToContain('audiences/public/50-enum-reference.md')
            ->expectsOutputToContain('audiences/public/60-query-surface-reference.md')
            ->assertExitCode(0);
    }

    /**
     * Test that a docs path with a trailing slash writes to the same paths.
     *
     * @return void
     */
    public function testTrailingSlashOnTheDocsPathWritesTheSamePaths(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.docs_path', $this->docsDir . '/');

        $this->runCommand()
            ->expectsOutputToContain(sprintf('Wrote %s.', $this->errorFile))
            ->expectsOutputToContain(sprintf('Wrote %s.', $this->enumFile))
            ->expectsOutputToContain(sprintf('Wrote %s.', $this->surfaceFile))
            ->assertExitCode(0);
    }

    /**
     * Test that the surface reference is written per audience, holding only the
     * resources it reaches.
     *
     * @return void
     */
    public function testSurfaceReferenceIsWrittenPerAudienceAndCarriesOnlyWhatItReaches(): void
    {
        $this->registerTwoAudiences();

        $this->runCommand()->assertExitCode(0);

        $public   = (string) file_get_contents($this->surfacePath('public'));
        $internal = (string) file_get_contents($this->surfacePath('internal'));

        self::assertStringContainsString('## User', $public);
        self::assertStringNotContainsString('QueryableTag', $public);

        self::assertStringContainsString('## QueryableTag', $internal);
        self::assertStringContainsString('| `name` | `name` | `exact` |', $internal);
    }

    /**
     * Test that a resource governing a kept surface's nested filters is
     * described although no model maps to it.
     *
     * @return void
     */
    public function testSurfaceReachedThroughAKeptRelationIsDescribed(): void
    {
        $this->runCommand()->assertExitCode(0);

        $contents = (string) file_get_contents($this->surfaceFile);

        self::assertStringContainsString(
            "\n### Post\n\n| Field | Key | Filter | Operators | Order | Search |\n| --- | --- | --- | --- | --- | --- |\n| `title` | `title` | `exact` |",
            $contents,
        );
    }

    /**
     * Test that the request bounds are written for every audience.
     *
     * @return void
     */
    public function testEveryAudienceReferenceCarriesTheSharedBounds(): void
    {
        $this->registerTwoAudiences();

        $this->runCommand()->assertExitCode(0);

        foreach (['public', 'internal'] as $audience) {

            $contents = (string) file_get_contents($this->surfacePath($audience));

            self::assertStringContainsString('| `max_nodes` | 100 |', $contents);
            self::assertStringContainsString("\n## Over-Budget Rejection\n", $contents);
        }
    }

    /**
     * Test that an application declaring no audiences gets one reference under
     * the default audience.
     *
     * @return void
     */
    public function testAnEmptyAudienceRegistryStillWritesTheDefaultAudienceReference(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.audiences', []);

        $this->runCommand()->assertExitCode(0);

        self::assertFileExists($this->surfacePath('public'));

        $contents = (string) file_get_contents($this->surfacePath('public'));

        self::assertStringContainsString("\n### User\n", $contents);
        self::assertStringContainsString('| `email` | `email` | `exact` |', $contents);
    }

    /**
     * Test that a failed export leaves every section unwritten.
     *
     * @return void
     */
    public function testFailedExportLeavesEverySectionUnwritten(): void
    {
        mkdir($this->docsDir . '/tags', 0o777, true);
        file_put_contents($this->docsDir . '/tags/Ghost.md', 'Ghost.');

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(sprintf('The tag description [%s/tags/Ghost.md] matches no tag in any audience.', $this->docsDir), '/') . '$/');

        try {
            $this->runCommand()->run();
        } finally {
            self::assertFileDoesNotExist($this->errorFile);
            self::assertFileDoesNotExist($this->enumFile);
            self::assertFileDoesNotExist($this->surfaceFile);
        }
    }

    /**
     * Test that only the configured guides are written.
     *
     * @return void
     */
    public function testOnlyTheEnabledGuidesAreWritten(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.generated_guides', ['error_catalogue']);

        $this->runCommand()->expectsOutputToContain(sprintf('Wrote %s.', $this->errorFile))->assertExitCode(0);

        self::assertFileDoesNotExist($this->enumFile);
        self::assertFileDoesNotExist($this->surfaceFile);

        $this->removeDirectory($this->docsDir);
        $this->getConfig()->set('api-toolkit.openapi.generated_guides', ['query_surface']);

        $this->runCommand()->assertExitCode(0);

        self::assertFileDoesNotExist($this->errorFile);
        self::assertFileDoesNotExist($this->enumFile);
        self::assertFileExists($this->surfaceFile);
    }

    /**
     * Test that with no guide enabled nothing is written and the command says
     * so.
     *
     * @return void
     */
    public function testNoEnabledGuideWritesNothing(): void
    {
        $writer = new class implements DocumentWriter {
            /** @var list<array<string, string>> The batches written. */
            public array $writes = [];

            /**
             * Record the batch written.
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
        $this->getConfig()->set('api-toolkit.openapi.generated_guides', []);

        $this->runCommand()
            ->expectsOutputToContain('No guide is enabled in api-toolkit.openapi.generated_guides.')
            ->assertExitCode(0);

        self::assertSame([], $writer->writes);
    }

    /**
     * Test that a guide left out runs none of its work, so an export failure
     * only the enum and surface references would meet does not fail the run.
     *
     * @return void
     */
    public function testDisabledGuideRunsNoExport(): void
    {
        mkdir($this->docsDir . '/tags', 0o777, true);
        file_put_contents($this->docsDir . '/tags/Ghost.md', 'Ghost.');

        $this->getConfig()->set('api-toolkit.openapi.generated_guides', ['error_catalogue']);

        $this->runCommand()->assertExitCode(0);

        self::assertFileExists($this->errorFile);
    }

    /**
     * Register two audiences with a resource reachable from only one of them.
     *
     * @return void
     */
    private function registerTwoAudiences(): void
    {
        $this->getConfig()->set('api-toolkit.openapi.audiences', ['public' => [], 'internal' => []]);
        $this->getConfig()->set('api-toolkit.resources.resource_map', [
            User::class         => UserResource::class,
            Organization::class => OrganizationResource::class,
            Tag::class          => QueryableTagResource::class,
        ]);

        $this->router()->get('tags', [InternalOnlyTagController::class, 'index']);
    }

    /**
     * Resolve the path the given audience's enum reference is written to.
     *
     * @param  string  $audience
     * @return string
     */
    private function enumPath(string $audience): string
    {
        return $this->docsDir . '/audiences/' . $audience . '/50-enum-reference.md';
    }

    /**
     * Resolve the path the given audience's surface reference is written to.
     *
     * @param  string  $audience
     * @return string
     */
    private function surfacePath(string $audience): string
    {
        return $this->docsDir . '/audiences/' . $audience . '/60-query-surface-reference.md';
    }

    /**
     * Remove a directory and everything beneath it.
     *
     * @param  string  $directory
     * @return void
     */
    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $entry) {

            if (is_dir($entry)) {
                $this->removeDirectory($entry);
                continue;
            }

            unlink($entry);
        }

        @rmdir($directory);
    }

    /**
     * Run the docs generate command, returning the pending command.
     *
     * @return \Illuminate\Testing\PendingCommand
     */
    private function runCommand(): PendingCommand
    {
        $command = $this->artisan(self::COMMAND);

        assert($command instanceof PendingCommand);

        return $command;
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
     * Register documented routes reaching every mapped resource.
     *
     * @return void
     */
    private function registerRoutes(): void
    {
        $router = $this->router();

        $router->get('users', [PathFixtureController::class, 'index']);
        $router->get('organizations', [PathOrganizationController::class, 'index']);
    }

    /**
     * Resolve the application router singleton.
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
