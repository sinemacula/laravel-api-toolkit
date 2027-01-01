<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\Attributes\SkipAuthorization;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Models\Document;
use Tests\Fixtures\Resources\DocumentSummaryResource;

/**
 * Fixture answering a versioned model with its additional resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Document::class, except: ['index', 'show', 'store', 'update', 'destroy'])]
final class DocumentSummaryController extends AuthorizedController
{
    /**
     * List the summaries.
     *
     * @return \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection
     */
    #[ResponseSchema(DocumentSummaryResource::class, collection: true)]
    public function index(): ApiResourceCollection
    {
        return new ApiResourceCollection(Document::query()->paginate(), DocumentSummaryResource::class);
    }

    /**
     * Show a summary.
     *
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentSummaryResource
     */
    #[ResponseSchema(DocumentSummaryResource::class)]
    public function show(Document $document): DocumentSummaryResource
    {
        return new DocumentSummaryResource($document);
    }

    /**
     * Create a document.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Tests\Fixtures\Resources\DocumentSummaryResource
     */
    #[ResponseSchema(DocumentSummaryResource::class)]
    public function store(Request $request): DocumentSummaryResource
    {
        return new DocumentSummaryResource(Document::create(['title' => $request->input('title')]));
    }

    /**
     * Retitle a document.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentSummaryResource
     */
    #[ResponseSchema(DocumentSummaryResource::class)]
    public function update(Request $request, Document $document): DocumentSummaryResource
    {
        $document->update(['title' => $request->input('title')]);

        return new DocumentSummaryResource($document);
    }

    /**
     * Delete a document, answering its last state.
     *
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentSummaryResource
     */
    #[ResponseSchema(DocumentSummaryResource::class)]
    #[ResponseStatus(HttpStatus::OK)]
    public function destroy(Document $document): DocumentSummaryResource
    {
        $document->delete();

        return new DocumentSummaryResource($document);
    }

    /**
     * Archive a document outside the resource actions.
     *
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentSummaryResource
     */
    #[ResponseSchema(DocumentSummaryResource::class)]
    #[SkipAuthorization]
    public function archive(Document $document): DocumentSummaryResource
    {
        return new DocumentSummaryResource($document);
    }
}
