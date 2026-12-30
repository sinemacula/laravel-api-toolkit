<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Validation;

use Illuminate\Http\Request;
use Illuminate\Validation\Validator;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;

/**
 * Validator after hook failing each list field that the JSON body sent as an
 * object, which the list rule accepts when its keys are absent or run from 0.
 *
 * A field that already failed keeps its own errors, as under bail.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class RefuseObjectsAsLists
{
    /**
     * Create a new RefuseObjectsAsLists instance.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function __construct(

        /** The request the validated input was read from. */
        private Request $request,
    ) {}

    /**
     * Add a list failure for each object sent for a list.
     *
     * @param  \Illuminate\Validation\Validator  $validator
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\BadRequestException
     */
    public function __invoke(Validator $validator): void
    {
        $attributes = $this->request->isJson() ? $this->listAttributes($validator) : [];

        if ($attributes === []) {
            return;
        }

        $document = $this->decodeBody();
        $failed   = $validator->failed();

        // The validator encodes a literal dot or asterisk in a key
        $encoded = array_keys($validator->parseData(['.' => null, '*' => null]));

        foreach ($attributes as $attribute) {

            $path  = array_map(static fn (string $segment): string => str_replace($encoded, ['.', '*'], $segment), explode('.', $attribute));
            $value = $this->valueAt($document, $path);

            if (!$value instanceof \stdClass || !array_is_list((array) $value) || isset($failed[implode('.', $path)])) {
                continue;
            }

            $validator->addFailure($attribute, 'List');
        }
    }

    /**
     * Return the attributes under a list rule whose input is an array.
     *
     * @param  \Illuminate\Validation\Validator  $validator
     * @return list<string>
     */
    private function listAttributes(Validator $validator): array
    {
        $attributes = array_map(strval(...), array_keys($validator->getRules()));

        return array_values(array_filter(
            $attributes,
            static fn (string $attribute): bool => $validator->hasRule($attribute, 'List') && is_array($validator->getValue($attribute)),
        ));
    }

    /**
     * Decode the JSON body with its objects kept apart from its arrays.
     *
     * @return mixed
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\BadRequestException
     */
    private function decodeBody(): mixed
    {
        $document = json_decode($this->request->getContent());

        // PHP cannot hold a property whose name starts with a NUL character
        if (json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME) {
            throw new BadRequestException;
        }

        return $document;
    }

    /**
     * Return the value at a path in the decoded body, or null.
     *
     * @param  mixed  $value
     * @param  array<int, string>  $path
     * @return mixed
     */
    private function valueAt(mixed $value, array $path): mixed
    {
        foreach ($path as $key) {
            $value = $value instanceof \stdClass ? $value->{$key} ?? null : $value[$key] ?? null;
        }

        return $value;
    }
}
