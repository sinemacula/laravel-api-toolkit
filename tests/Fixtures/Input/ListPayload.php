<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Input;

use SineMacula\ApiToolkit\Services\Input\Payload;

/**
 * Payload fixture ruling lists at the top level, below a wildcard and under a
 * key holding a dot, beside a map that may be an object.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ListPayload extends Payload
{
    /**
     * Create a new ListPayload instance.
     *
     * @param  array<int, mixed>  $items
     * @param  array<int, mixed>  $groups
     * @param  array<string, mixed>  $options
     */
    public function __construct(

        /** The items that replace the current ones. */
        public readonly array $items,

        /** The groups, each with its own tags. */
        public readonly array $groups = [],

        /** The options by name. */
        public readonly array $options = [],
    ) {}

    /**
     * Return the Laravel validation rules for this input.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return [
            'items'         => ['present', 'array', 'list'],
            'groups'        => ['sometimes', 'array'],
            'groups.*.tags' => ['exclude_if:options.untagged,true', 'sometimes', 'list'],
            'options'       => ['sometimes', 'array'],
            'labels\.all'   => ['sometimes', 'list'],
            'names'         => ['sometimes', 'required', 'list'],
            'codes'         => ['sometimes', 'list'],
            'codes.0'       => ['exclude'],
        ];
    }

    /**
     * Return the custom validation messages for this input.
     *
     * @return array<string, string>
     */
    #[\Override]
    public static function messages(): array
    {
        return ['items.list' => 'Send the items as a list.'];
    }
}
