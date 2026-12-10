<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Declare the example of one of an action's path parameters, in place of the
 * value generated from its schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class PathParameterExample
{
    /**
     * Create a new path-parameter-example directive.
     *
     * @param  string  $name
     * @param  float|int|string  $value
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The name of the path parameter, as the route declares it. */
        public string $name,

        /** The example value of the parameter. */
        public float|int|string $value,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('A path parameter example must name its parameter');
        }
    }
}
