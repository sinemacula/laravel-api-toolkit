<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\OpenApi\ExportResult;
use SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Artisan command to export the toolkit's OpenAPI 3.1 document.
 *
 * Every audience is exported before anything is written, so one empty audience
 * fails the whole run unless --allow-empty is passed, and a document that
 * cannot be staged replaces none of them.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ExportOpenApiCommand extends Command
{
    /** @var string The notice printed when the export runs without a database */
    private const string NO_DATABASE_NOTICE = 'No database connection - field types and nullability are inferred'
        . ' from declared casts only; run against a database for the most accurate output.';

    /** @var int The flags every document is serialized with */
    private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @var string The console command signature */
    protected $signature = <<<'EOD'
        api-toolkit:export-openapi
                {--output= : The path to write the OpenAPI document to}
                {--audience= : The audience to export; defaults to the configured default audience}
                {--all : Export every configured audience, each to its own output path}
                {--api-version= : The API version to export; defaults to the newest one clients can select}
                {--all-versions : Export every API version not retired, each to its own output path, with a manifest}
                {--allow-empty : Write the document and exit successfully even when an audience documents no operations}
        EOD;

    /** @var string The console command description */
    protected $description = 'Export the toolkit metadata as an OpenAPI 3.1 document';

    /**
     * Execute the console command.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents  $exporter
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter  $writer
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     * @return int
     */
    public function handle(ExportOpenApiComponents $exporter, DocumentWriter $writer, AudienceConfiguration $audiences): int
    {
        if (!$this->hasDatabaseConnection()) {
            $this->warn(self::NO_DATABASE_NOTICE);
        }

        $targets  = $this->resolveAudiences($audiences);
        $versions = $this->resolveApiVersions();

        if ($targets === null || $versions === null) {
            return self::FAILURE;
        }

        $exports = $this->exportDocuments($exporter, $targets, $versions);
        $empty   = $this->emptyExports($exports);

        foreach ($exports as [, , $result]) {
            foreach ($result->skippedExamples as $skipped) {
                $this->warn($skipped);
            }
        }

        if ($empty !== [] && $this->option('allow-empty') !== true) {
            $this->reportEmptyExports($empty);

            return self::FAILURE;
        }

        $this->write($writer, $targets, $exports);

        return self::SUCCESS;
    }

    /**
     * Write every export, beside the manifest when one is wanted, in one batch
     * and report each.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter  $writer
     * @param  list<string>  $targets
     * @param  list<array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>  $exports
     * @return void
     */
    private function write(DocumentWriter $writer, array $targets, array $exports): void
    {
        $written   = $this->keyByPath($exports);
        $documents = array_map(static fn (array $export): string => json_encode($export[2]->document, self::JSON_FLAGS) . "\n", $written);
        $manifest  = $this->manifestPath();

        if ($manifest !== null) {
            $documents[$manifest] = json_encode($this->manifest($targets, $written), self::JSON_FLAGS) . "\n";
        }

        $writer->write($documents);

        foreach ($written as $path => [$audience, $version, $result]) {
            $this->reportWritten($result, $path, $audience, $version);
        }

        if ($manifest === null) {
            return;
        }

        $this->components->info(sprintf('Wrote the manifest of %d document(s) to %s.', count($written), $manifest));
    }

    /**
     * Key each export by the path it is written to.
     *
     * @param  list<array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>  $exports
     * @return array<string, array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>
     */
    private function keyByPath(array $exports): array
    {
        $base    = $this->resolveOutputPath();
        $perFile = $this->option('all') === true || $this->option('all-versions') === true;
        $keyed   = [];

        foreach ($exports as $export) {
            $segment = $export[1] === null ? $export[0] : $export[0] . '.' . $export[1];

            $keyed[$perFile ? $this->insertBeforeExtension($base, $segment) : $base] = $export;
        }

        return $keyed;
    }

    /**
     * Export the document for every target audience at every target API
     * version, paired with both.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents  $exporter
     * @param  list<string>  $targets
     * @param  list<string|null>  $versions
     * @return list<array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>
     */
    private function exportDocuments(ExportOpenApiComponents $exporter, array $targets, array $versions): array
    {
        $exports = [];

        foreach ($targets as $audience) {
            foreach ($versions as $version) {
                $exports[] = [$audience, $version, $exporter->export($audience, $version)];
            }
        }

        return $exports;
    }

    /**
     * Resolve the API versions to export, null standing for an unversioned
     * export, or report and return null when none can be exported.
     *
     * @return list<string|null>|null
     */
    private function resolveApiVersions(): ?array
    {
        $requested = $this->option('api-version');
        $requested = is_string($requested) && $requested !== '' ? $requested : null;
        $all       = $this->option('all-versions') === true;

        if (VersioningSettings::isEnabled()) {
            return $this->resolvePublishedVersions($requested, $all);
        }

        if ($requested !== null || $all) {
            $this->components->error('API versioning is disabled; enable api-toolkit.versioning.enabled to export a version.');

            return null;
        }

        return [null];
    }

    /**
     * Resolve the published versions to export: every one not retired, the one
     * requested, or else the newest clients can select; or report and return
     * null when there is none.
     *
     * @param  string|null  $requested
     * @param  bool  $all
     * @return list<string>|null
     */
    private function resolvePublishedVersions(?string $requested, bool $all): ?array
    {
        $registry   = VersioningSettings::registry();
        $exportable = array_column(array_filter($registry->all(), static fn (ApiVersion $version): bool => !$version->retired), 'date');
        $latest     = $registry->latest()?->date;

        $versions = match (true) {
            $all                => $exportable,
            $requested !== null => in_array($requested, $exportable, true) ? [$requested] : [],
            default             => $latest === null ? [] : [$latest],
        };

        if ($versions !== []) {
            return $versions;
        }

        $this->components->error(sprintf(
            'No API version to export%s. Exportable versions: %s.',
            $requested === null ? '' : ' as [' . $requested . ']',
            implode(', ', $exportable) ?: '(none)',
        ));

        return null;
    }

    /**
     * Build the manifest of the written documents and the audiences they cover,
     * each document's path relative to the manifest.
     *
     * @param  list<string>  $audiences
     * @param  array<string, array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>  $written
     * @return array<string, list<mixed>>
     */
    private function manifest(array $audiences, array $written): array
    {
        $registry  = VersioningSettings::registry();
        $documents = [];

        foreach ($written as $path => [$audience, $date]) {

            $version = $registry->get((string) $date);

            $documents[] = [
                'audience'      => $audience,
                'version'       => $version->date,
                'path'          => basename($path),
                'status'        => $version->status()->value,
                'deprecated_at' => $version->deprecatedAt,
                'sunset_at'     => $version->sunsetAt,
            ];
        }

        return ['audiences' => $audiences, 'documents' => $documents];
    }

    /**
     * Resolve the path of the manifest an export of every API version writes,
     * or null for any other export.
     *
     * @return string|null
     */
    private function manifestPath(): ?string
    {
        return $this->option('all-versions') === true ? $this->insertBeforeExtension($this->resolveOutputPath(), 'manifest') : null;
    }

    /**
     * List the audience and API version of each export that documents no
     * operations.
     *
     * @param  list<array{string, string|null, \SineMacula\ApiToolkit\OpenApi\ExportResult}>  $exports
     * @return list<array{string, string|null}>
     */
    private function emptyExports(array $exports): array
    {
        $empty = [];

        foreach ($exports as [$audience, $version, $result]) {
            if ($result->operationCount !== 0) {
                continue;
            }

            $empty[] = [$audience, $version];
        }

        return $empty;
    }

    /**
     * Report every export that documents no operations.
     *
     * @param  list<array{string, string|null}>  $exports
     * @return void
     */
    private function reportEmptyExports(array $exports): void
    {
        foreach ($exports as [$audience, $version]) {
            $this->components->error(sprintf(
                'The [%s] audience%s documents no operations; no route reaches it after the namespace exclusions and its posture.',
                $audience,
                $this->atVersion($version),
            ));
        }

        $this->components->error(
            'Nothing was written. Document a route for every exported audience, or pass --allow-empty to write empty documents.',
        );
    }

    /**
     * Describe the API version an export is at, if any, to follow its audience.
     *
     * @param  string|null  $version
     * @return string
     */
    private function atVersion(?string $version): string
    {
        return $version === null ? '' : sprintf(' at API version [%s]', $version);
    }

    /**
     * Resolve the audiences to export, or null when a named one is unknown.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     * @return list<string>|null
     */
    private function resolveAudiences(AudienceConfiguration $audiences): ?array
    {
        if ($this->option('all')) {
            $names = $audiences->names();

            return $names === [] ? [$audiences->defaultAudience()] : $names;
        }

        $requested = $this->option('audience');

        if (!is_string($requested) || $requested === '') {
            return [$audiences->defaultAudience()];
        }

        return $this->resolveNamedAudience($audiences, $requested);
    }

    /**
     * Resolve a single named audience, or report it and return null.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Resolution\AudienceConfiguration  $audiences
     * @param  string  $requested
     * @return list<string>|null
     */
    private function resolveNamedAudience(AudienceConfiguration $audiences, string $requested): ?array
    {
        if ($audiences->has($requested)) {
            return [$requested];
        }

        $this->components->error(sprintf(
            'Unknown audience [%s]. Configured audiences: %s.',
            $requested,
            implode(', ', $audiences->names()) ?: '(none)',
        ));

        return null;
    }

    /**
     * Report the document written for the audience at the API version, if any.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\ExportResult  $result
     * @param  string  $path
     * @param  string  $audience
     * @param  string|null  $version
     * @return void
     */
    private function reportWritten(ExportResult $result, string $path, string $audience, ?string $version): void
    {
        if ($result->operationCount === 0) {
            $this->components->warn(sprintf('The [%s] audience%s documents no operations; wrote an empty document to %s.', $audience, $this->atVersion($version), $path));

            return;
        }

        $this->components->info(sprintf(
            'Exported %d operation(s), %d resource schema(s), %d query parameter(s), and %d error example(s) for the %s audience%s to %s.',
            $result->operationCount,
            $result->resourceCount,
            $result->parameterCount,
            $result->errorExampleCount,
            $audience,
            $this->atVersion($version),
            $path,
        ));
    }

    /**
     * Determine whether a live database connection is available.
     *
     * @return bool
     */
    private function hasDatabaseConnection(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown
            return false;
        }
    }

    /**
     * Resolve the base output path from the option or the config.
     *
     * @return string
     */
    private function resolveOutputPath(): string
    {
        $option = $this->option('output');

        if (is_string($option) && $option !== '') {
            return $option;
        }

        return OpenApiSettings::output();
    }

    /**
     * Insert a segment before the extension of the base output path, e.g.
     * openapi.public.json.
     *
     * @param  string  $base
     * @param  string  $segment
     * @return string
     */
    private function insertBeforeExtension(string $base, string $segment): string
    {
        $extension = pathinfo($base, PATHINFO_EXTENSION);

        if ($extension === '') {
            return $base . '.' . $segment;
        }

        return substr($base, 0, -(strlen($extension) + 1)) . '.' . $segment . '.' . $extension;
    }
}
