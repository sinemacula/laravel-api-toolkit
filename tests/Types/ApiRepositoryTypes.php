<?php

declare(strict_types = 1);

namespace Tests\Types;

use function PHPStan\Testing\assertType;

use Tests\Fixtures\Repositories\DocumentRepository;

/**
 * Static type assertions for a repository bound to its model, checked by the
 * analyser and never executed.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ApiRepositoryTypes
{
    /**
     * Assert that a locked read returns the repository's model.
     *
     * @param  \Tests\Fixtures\Repositories\DocumentRepository  $documents
     * @return void
     *
     * @throws \Throwable
     */
    public function findForUpdate(DocumentRepository $documents): void
    {
        assertType('Tests\Fixtures\Models\Document', $documents->findForUpdate(1));
    }

    /**
     * Assert that a write takes the repository's model.
     *
     * @param  \Tests\Fixtures\Repositories\DocumentRepository  $documents
     * @return void
     */
    public function persist(DocumentRepository $documents): void
    {
        assertType('Closure(Tests\Fixtures\Models\Document, array<string, mixed>|Illuminate\Support\Collection<string, mixed>): bool', $documents->persist(...));
    }

    /**
     * Assert that a page holds the repository's model in either pagination
     * mode.
     *
     * @param  \Tests\Fixtures\Repositories\DocumentRepository  $documents
     * @return void
     *
     * @throws \Throwable
     */
    public function paginate(DocumentRepository $documents): void
    {
        $offset = 'Illuminate\Pagination\LengthAwarePaginator<int, Tests\Fixtures\Models\Document>';
        $cursor = 'SineMacula\ApiToolkit\Repositories\Pagination\RawCursorPaginator<int, Tests\Fixtures\Models\Document>';

        assertType($offset . '|' . $cursor, $documents->paginate());
    }

    /**
     * Assert that reads forwarded to the query builder return the repository's
     * model.
     *
     * @param  \Tests\Fixtures\Repositories\DocumentRepository  $documents
     * @return void
     */
    public function forwardedReads(DocumentRepository $documents): void
    {
        assertType('Tests\Fixtures\Models\Document|null', $documents->find(1));
        assertType('Tests\Fixtures\Models\Document', $documents->create([]));
        assertType('Illuminate\Database\Eloquent\Collection<int, Tests\Fixtures\Models\Document>', $documents->get());
    }
}
