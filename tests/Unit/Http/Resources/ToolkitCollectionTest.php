<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Http\Resources\ReportCollection;
use SineMacula\ApiToolkit\Http\Resources\ToolkitCollection;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Resources\ResourceNode;
use SineMacula\Exporter\Http\ExportNegotiator;
use SineMacula\Http\Enums\HttpMethod;
use Tests\Fixtures\Reports\SalesSummaryResource;
use Tests\Fixtures\Reports\SalesSummaryRow;
use Tests\Fixtures\Versioning\ScriptedChange;
use Tests\TestCase;

/**
 * Tests for the shared toolkit resource collection base.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ToolkitCollection::class)]
final class ToolkitCollectionTest extends TestCase
{
    /**
     * Test that toResponse returns the native envelope, without the export
     * negotiation Vary header, when the exporter is not bound.
     *
     * @return void
     */
    public function testToResponseFallsBackToNativeEnvelopeWhenExporterUnbound(): void
    {
        self::assertFalse(App::bound(ExportNegotiator::class));

        $rows = collect([
            new SalesSummaryRow('2026-01', 5, '50.00'),
            new SalesSummaryRow('2026-02', 9, '90.00'),
        ]);

        $collection = new ReportCollection($rows, SalesSummaryResource::class);

        $response = $collection->toResponse(Request::create('/', HttpMethod::GET->getVerb()));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Vary'));
    }

    /**
     * Test that a collection is held as a node tree for a version that reshapes
     * it, and left as encoded otherwise.
     *
     * @return void
     */
    public function testCollectionIsHeldForAVersionThatReshapesIt(): void
    {
        $collection = new ReportCollection(collect([new SalesSummaryRow('2026-01', 5, '50.00')]), SalesSummaryResource::class);

        self::assertSame(['data' => [['_type' => 'sales-summary', 'month' => '2026-01', 'units' => 5, 'revenue' => '50.00']]], $this->downgraded($collection, true));
        self::assertSame(['data' => [['_type' => 'sales-summary', 'month' => '2026-01', 'orders' => 5, 'revenue' => '50.00']]], $this->downgraded($collection, false));
    }

    /**
     * Test that a held page keeps the query its links carry, all of it or the
     * parameters given.
     *
     * @return void
     */
    public function testHeldPageKeepsTheQueryItsLinksCarry(): void
    {
        $page = static fn (): LengthAwarePaginator => new LengthAwarePaginator([new SalesSummaryRow('2026-01', 5, '50.00')], 2, 1, 1, ['path' => 'http://localhost/reports']);

        $preserved = $this->downgraded((new ReportCollection($page(), SalesSummaryResource::class))->preserveQuery(), true);
        $given     = $this->downgraded((new ReportCollection($page(), SalesSummaryResource::class))->withQuery(['region' => 'eu']), true);
        $neither   = $this->downgraded(new ReportCollection($page(), SalesSummaryResource::class), true);

        self::assertSame('http://localhost/reports?month=2026-01&page=2', data_get($preserved, 'links.next'));
        self::assertSame('http://localhost/reports?region=eu&page=2', data_get($given, 'links.next'));
        self::assertSame('http://localhost/reports?page=2', data_get($neither, 'links.next'));
        self::assertSame(5, data_get($neither, 'data.0.units'));
    }

    /**
     * Respond with the collection to a request whose version reshapes the
     * report or not, and return the body once downgraded.
     *
     * @param  \SineMacula\ApiToolkit\Http\Resources\ToolkitCollection  $collection
     * @param  bool  $reshapes
     * @return array<array-key, mixed>
     */
    private function downgraded(ToolkitCollection $collection, bool $reshapes): array
    {
        $request = Request::create('/reports?month=2026-01', HttpMethod::GET->getVerb());
        $change  = new ScriptedChange(
            schemaClasses: $reshapes ? [SalesSummaryResource::class] : [],
            onResource: static fn (ResourceNode $node) => $node->rename('orders', 'units'),
        );

        $downgrader = new Downgrader([$change], ['reports.index', 'ReportController@index']);

        $request->attributes->set(Downgrader::class, $downgrader);

        $response = $collection->toResponse($request);

        $downgrader->settle($request, $response);

        self::assertInstanceOf(JsonResponse::class, $response);

        $body = $response->getData(true);

        self::assertIsArray($body);

        return $body;
    }
}
