<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Facades\App;
use SineMacula\ApiToolkit\Http\Resources\Concerns\ProvidesApiEnvelope;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Resources\TreeResourceResponse;
use SineMacula\Exporter\Http\ExportNegotiator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for every toolkit resource collection.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class ToolkitCollection extends AnonymousResourceCollection
{
    use ProvidesApiEnvelope;

    /**
     * Negotiate an export response, falling back to the JSON envelope.
     *
     * The exporter is optional; when unbound the envelope is returned as is.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @phpstan-ignore method.childReturnType
     */
    #[\Override]
    public function toResponse(mixed $request): Response
    {
        $class = ExportNegotiator::class;

        if (!App::bound($class)) {
            return $this->jsonResponse($request);
        }

        $negotiator = App::make($class);
        assert($negotiator instanceof ExportNegotiator);

        return $negotiator->collection($this, class_exists($this->collects) ? $this->collects : null, $request)
            ?? ExportNegotiator::varyAccept($this->jsonResponse($request));
    }

    /**
     * Build the JSON envelope, held as a node tree when the request's version
     * reshapes it.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @throws \LogicException
     */
    private function jsonResponse(Request $request): JsonResponse
    {
        if (Downgrader::of($request)?->reshapesResponses() !== true) {
            return parent::toResponse($request);
        }

        if ($this->resource instanceof AbstractPaginator || $this->resource instanceof AbstractCursorPaginator) {
            $this->resource->appends($this->preserveAllQueryParameters ? $request->query() : $this->queryParameters ?? []);
        }

        return (new TreeResourceResponse($this))->toResponse($request);
    }
}
