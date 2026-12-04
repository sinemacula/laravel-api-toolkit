<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Resources;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\PaginatedResourceResponse;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use SineMacula\ApiToolkit\Versioning\Downgrader;

/**
 * The JSON response of a resource, paginated or not, held as a node tree until
 * the request's version downgrades it.
 *
 * The body is wrapped as the standard response wraps it, and the current
 * contract is encoded at once, so the response is whole even when nothing
 * downgrades it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class TreeResourceResponse extends PaginatedResourceResponse
{
    /**
     * Create an HTTP response that represents the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @throws \LogicException
     */
    #[\Override]
    public function toResponse(mixed $request): JsonResponse
    {
        $resource = $this->resource;

        assert($resource instanceof JsonResource);

        $paginator = $resource->resource instanceof AbstractPaginator || $resource->resource instanceof AbstractCursorPaginator ? $resource->resource : null;
        $data      = $resource->resolve($request);
        $extra     = array_merge_recursive($paginator === null ? [] : $this->paginationInformation($request), $resource->with($request), $resource->additional);
        $wrapped   = $this->haveDefaultWrapperAndDataIsUnwrapped($data) || $this->haveAdditionalInformationAndDataIsUnwrapped($data, $extra, []);
        $body      = $this->wrap($data, $extra);
        $key       = $this->wrapper() ?? 'data';

        if ($wrapped) {
            /** @var array<array-key, mixed> $resolved */
            $resolved   = $body[$key];
            $body[$key] = ResourceTree::build($resource, $resolved);
        } else {
            $body = ResourceTree::build($resource, $body);
        }

        $response = response()->json(ResourceTree::materialise($body), $this->calculateStatus(), [], $resource->jsonOptions());

        $original = static fn (mixed $member): mixed => $member instanceof JsonResource ? $member->resource : null;

        $response->original = $paginator?->getCollection()->map($original) ?? $resource->resource;

        $resource->withResponse($request, $response);

        Downgrader::of($request)?->defer($response, $body);

        return $response;
    }
}
