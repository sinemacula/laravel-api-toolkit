<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Contracts;

/**
 * Contract for a validation rule object that describes what it enforces.
 *
 * The keywords its schema holds are added to every field the rule validates.
 * The field's type and values still come from its rules, so the schema may set
 * only `format`, `pattern`, `minLength`, `maxLength`, `contentMediaType`,
 * `contentEncoding`, `minimum`, `maximum`, `exclusiveMinimum`,
 * `exclusiveMaximum`, `multipleOf`, `minItems`, `maxItems`, `uniqueItems`,
 * `minProperties` and `maxProperties`.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface DefinesRuleSchema
{
    /**
     * Return the JSON Schema keywords the rule enforces.
     *
     * @return array<array-key, mixed>
     */
    public function ruleSchema(): array;
}
