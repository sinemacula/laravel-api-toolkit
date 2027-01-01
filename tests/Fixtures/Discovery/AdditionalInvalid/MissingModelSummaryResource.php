<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Discovery\AdditionalInvalid;

use SineMacula\ApiToolkit\Attributes\ForModel;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Schema\Field;

/**
 * An additional resource whose declared model does not exist.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @phpstan-ignore argument.type
 */
#[ForModel('Tests\Fixtures\Models\DoesNotExist', canonical: false)]
final class MissingModelSummaryResource extends ApiResource
{
    /** @var string */
    public const string RESOURCE_TYPE = 'missing_model_summaries';

    /** @var array<int, string> */
    protected static array $default = ['id'];

    /**
     * Return the resource schema.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public static function schema(): array
    {
        return Field::set(
            Field::scalar('id'),
        );
    }
}
