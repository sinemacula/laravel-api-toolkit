<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources\Batching;

/**
 * The values one resource settled before rendering, so its render runs no guard
 * and wraps no child a second time.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class PreparedFields
{
    /** @var array<string, array{mixed, bool}> Each value and whether its relation was cut, keyed by field */
    private array $values = [];

    /**
     * Hold a field's value until the resource renders.
     *
     * @param  string  $field
     * @param  mixed  $value
     * @param  bool  $truncated
     * @return void
     */
    public function hold(string $field, mixed $value, bool $truncated = false): void
    {
        $this->values[$field] = [$value, $truncated];
    }

    /**
     * Return a field's value and whether its relation was cut, or null when the
     * field was not prepared.
     *
     * @param  string  $field
     * @return array{mixed, bool}|null
     */
    public function get(string $field): ?array
    {
        return $this->values[$field] ?? null;
    }
}
