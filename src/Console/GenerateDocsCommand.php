<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Console;

use Illuminate\Console\Command;
use SineMacula\ApiToolkit\Config\OpenApiGuideSettings;
use SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Docs\AudienceQuerySurfaceCollector;
use SineMacula\ApiToolkit\OpenApi\Docs\DocsDirectory;
use SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\GeneratedGuide;
use SineMacula\ApiToolkit\OpenApi\Docs\ErrorCatalogueDocGenerator;
use SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator;
use SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector;

/**
 * Artisan command to generate the reference documentation sections.
 *
 * The enum and query surface references disclose what an audience's document
 * carries, so they are written per audience; the error catalogue is shared.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class GenerateDocsCommand extends Command
{
    /** @var string The console command signature */
    protected $signature = 'api-toolkit:docs:generate';

    /** @var string The console command description */
    protected $description = 'Generate the auto-generated OpenAPI reference documentation sections';

    /**
     * Execute the console command.
     *
     * Only the configured guides are generated, each before any is written, so
     * a failed export leaves the docs directory untouched and a section that
     * cannot be staged replaces no file.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\ErrorCatalogueDocGenerator  $errors
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator  $enums
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator  $surface
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector  $collector
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\AudienceQuerySurfaceCollector  $surfaces
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\DocumentWriter  $writer
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\DocsDirectory  $docs
     * @return int
     */
    public function handle(
        MetadataCatalogue $catalogue,
        ErrorCatalogueDocGenerator $errors,
        EnumReferenceDocGenerator $enums,
        QuerySurfaceDocGenerator $surface,
        ReferencedEnumCollector $collector,
        AudienceQuerySurfaceCollector $surfaces,
        DocumentWriter $writer,
        DocsDirectory $docs,
    ): int {
        $guides = OpenApiGuideSettings::generatedGuides();

        if ($guides === []) {
            $this->components->info('No guide is enabled in api-toolkit.openapi.generated_guides.');

            return self::SUCCESS;
        }

        $directory = rtrim($docs->root(), '/') . '/';
        $files     = [];

        foreach ($guides as $guide) {
            $files += match ($guide) {
                GeneratedGuide::ERROR_CATALOGUE => [$directory . $guide->file() => $errors->generate($catalogue->getErrorCatalogue())],
                GeneratedGuide::ENUM_REFERENCE  => $this->enumReferences($docs, $enums, $collector),
                GeneratedGuide::QUERY_SURFACE   => $this->surfaceReferences($docs, $catalogue, $surface, $surfaces),
            };
        }

        $writer->write($files);

        foreach (array_keys($files) as $path) {
            $this->components->info(sprintf('Wrote %s.', $path));
        }

        return self::SUCCESS;
    }

    /**
     * Generate one enum reference per audience, keyed by its path.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\DocsDirectory  $docs
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\EnumReferenceDocGenerator  $enums
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\ReferencedEnumCollector  $collector
     * @return array<string, string>
     */
    private function enumReferences(DocsDirectory $docs, EnumReferenceDocGenerator $enums, ReferencedEnumCollector $collector): array
    {
        $references = [];

        foreach ($collector->collect() as $audience => $carried) {
            $references[$docs->audienceRoot($audience) . '/' . GeneratedGuide::ENUM_REFERENCE->file()] = $enums->generate($carried);
        }

        return $references;
    }

    /**
     * Generate one query surface reference per audience, keyed by its path.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\DocsDirectory  $docs
     * @param  \SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue  $catalogue
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator  $surface
     * @param  \SineMacula\ApiToolkit\OpenApi\Docs\AudienceQuerySurfaceCollector  $surfaces
     * @return array<string, string>
     */
    private function surfaceReferences(DocsDirectory $docs, MetadataCatalogue $catalogue, QuerySurfaceDocGenerator $surface, AudienceQuerySurfaceCollector $surfaces): array
    {
        $limits     = $catalogue->getQueryLimits();
        $bounds     = $catalogue->getSearchBounds();
        $references = [];

        foreach ($surfaces->collect() as $audience => $reached) {
            $references[$docs->audienceRoot($audience) . '/' . GeneratedGuide::QUERY_SURFACE->file()] = $surface->generate($reached, $limits, $bounds);
        }

        return $references;
    }
}
