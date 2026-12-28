<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Repositories;

use SineMacula\ApiToolkit\Repositories\ApiRepository;
use Tests\Fixtures\Models\ReplicatedDocument;

/**
 * Fixture repository over a document whose version something else advances.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @extends \SineMacula\ApiToolkit\Repositories\ApiRepository<\Tests\Fixtures\Models\ReplicatedDocument>
 */
final class ReplicatedDocumentRepository extends ApiRepository
{
    /**
     * Return the model class.
     *
     * @return class-string<\Tests\Fixtures\Models\ReplicatedDocument>
     */
    #[\Override]
    public function model(): string
    {
        return ReplicatedDocument::class;
    }
}
