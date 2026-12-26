<?php

declare(strict_types = 1);

namespace Tests\Integration\Exports;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Group;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\Concerns\DerivesTabularSchema;
use SineMacula\Exporter\ExporterServiceProvider;
use SineMacula\Exporter\ResourceExport;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\BatchedExportResource;
use Tests\Fixtures\Support\RecordedBatches;
use Tests\TestCase;

/**
 * Tests for exporting a resource with a batched field.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApiResource::class)]
#[CoversTrait(DerivesTabularSchema::class)]
#[Group('exporter')]
final class BatchedFieldExportTest extends TestCase
{
    /**
     * Set up each test with three users and an export of each kind.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Alice', 'Bob', 'Cara'] as $name) {
            User::create(['name' => $name, 'email' => strtolower($name) . '@example.com']);
        }

        RecordedBatches::reset(['score' => [1 => 10, 2 => 20, 3 => 30]]);

        Route::get('/page', static fn () => BatchedExportResource::collection(User::query()->orderBy('id')->get()));
        Route::get('/full', static fn (Request $request) => ResourceExport::forQuery(User::query(), BatchedExportResource::class)
            ->chunk(2)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($request));
    }

    /**
     * Test that an exported page loads the field once.
     *
     * @return void
     */
    public function testAnExportedPageLoadsTheFieldOnce(): void
    {
        self::assertSame([10, 20, 30], $this->scores('/page'));
        self::assertSame([[1, 2, 3]], RecordedBatches::calls('score'));
    }

    /**
     * Test that a streamed export loads the field once per chunk.
     *
     * @return void
     */
    public function testAStreamedExportLoadsTheFieldOncePerChunk(): void
    {
        self::assertSame([10, 20, 30], $this->scores('/full'));
        self::assertSame([[1, 2], [3]], RecordedBatches::calls('score'));
    }

    /**
     * Test that a tabular export leaves the field out and loads nothing.
     *
     * @return void
     */
    public function testATabularExportLeavesTheFieldOut(): void
    {
        $content = $this->get('/page', ['Accept' => 'text/csv'])->assertOk()->streamedContent();

        self::assertStringContainsString('Alice', $content);
        self::assertStringNotContainsStringIgnoringCase('score', $content);
        self::assertSame([], RecordedBatches::calls('score'));
    }

    /**
     * Get the package providers.
     *
     * @param  mixed  $app
     * @return array<int, class-string>
     */
    #[\Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), ExporterServiceProvider::class];
    }

    /**
     * Export the path as NDJSON and return each row's score.
     *
     * @param  string  $path
     * @return list<mixed>
     */
    private function scores(string $path): array
    {
        $lines = explode("\n", trim($this->get($path, ['Accept' => 'application/x-ndjson'])->assertOk()->streamedContent()));

        return array_map(static fn (string $line): mixed => data_get(json_decode($line, true), 'score'), $lines);
    }
}
