<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Contracts\Validation\ValidationRule;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesRuleSchema;

/**
 * Fixture rule object accepting only an HTTPS URL with a host on port 443, and
 * describing the format and pattern it enforces.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class HttpsUrl implements DefinesRuleSchema, ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     * @return void
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;

        if (is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? '') !== '' && ($parts['port'] ?? 443) === 443) {
            return;
        }

        $fail('The :attribute must be an HTTPS URL on port 443.');
    }

    /**
     * Return the JSON Schema keywords the rule enforces.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function ruleSchema(): array
    {
        return ['format' => 'uri', 'pattern' => '^https://'];
    }
}
