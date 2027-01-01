<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseStatus;
use SineMacula\ApiToolkit\Services\Input\ArrayInput;
use SineMacula\ApiToolkit\Services\ServiceContext;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Models\Document;
use Tests\Fixtures\Resources\DocumentResource;
use Tests\Fixtures\Services\RetitleDocumentService;
use Tests\Fixtures\Services\StubActor;

/**
 * Fixture resource controller showing and retitling a versioned document.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Document::class, except: ['show', 'update', 'destroy'])]
final class ParityDocumentController extends AuthorizedController
{
    /**
     * Show a bound document.
     *
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentResource
     */
    public function show(Document $document): DocumentResource
    {
        return new DocumentResource($document, true);
    }

    /**
     * Retitle a bound document under the request's If-Match precondition.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentResource
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\PreconditionFailedException
     * @throws \Throwable
     */
    public function update(Request $request, Document $document): DocumentResource
    {
        $retitled = RetitleDocumentService::make(new ArrayInput(['id' => $document->id, 'title' => $request->input('title')]))
            ->withContext(ServiceContext::fromRequest($request, new StubActor))
            ->runOrFail();

        return new DocumentResource($retitled, true);
    }

    /**
     * Delete a bound document, answering its last state.
     *
     * @param  \Tests\Fixtures\Models\Document  $document
     * @return \Tests\Fixtures\Resources\DocumentResource
     */
    #[ResponseSchema(DocumentResource::class)]
    #[ResponseStatus(HttpStatus::OK)]
    public function destroy(Document $document): DocumentResource
    {
        $document->delete();

        return new DocumentResource($document);
    }
}
