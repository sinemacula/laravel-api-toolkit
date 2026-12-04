<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

/**
 * Names the rules that require or prohibit a field by the value of another.
 *
 * Each rule requires or prohibits its field in the `then` or `else` branch of a
 * condition on the other field, which compares its value with the rule's
 * values, with them only once it is sent, or with the values the accepted or
 * declined rule takes. A present rule requires the field and a missing rule
 * prohibits it, as presence is all the schema checks.
 *
 * @phpstan-type Definition array{
 *     effect: 'required'|'prohibited',
 *     branch: 'then'|'else',
 *     comparison: 'sent'|'values'|'accepted'|'declined',
 *     arity: int<1, 2>,
 * }
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ValuePresenceRules
{
    /** Each rule's effect, the branch it applies in and its comparison */
    private const array RULES = [
        'required_if'            => ['required', 'then', 'sent'],
        'required_unless'        => ['required', 'else', 'values'],
        'present_if'             => ['required', 'then', 'values'],
        'present_unless'         => ['required', 'else', 'values'],
        'prohibited_if'          => ['prohibited', 'then', 'values'],
        'prohibited_unless'      => ['prohibited', 'else', 'values'],
        'missing_if'             => ['prohibited', 'then', 'values'],
        'missing_unless'         => ['prohibited', 'else', 'values'],
        'required_if_accepted'   => ['required', 'then', 'accepted'],
        'required_if_declined'   => ['required', 'then', 'declined'],
        'prohibited_if_accepted' => ['prohibited', 'then', 'accepted'],
        'prohibited_if_declined' => ['prohibited', 'then', 'declined'],
    ];

    /**
     * Read how the rule governs its field, with the number of arguments it
     * needs, or null when it is no such rule.
     *
     * @param  string  $rule
     * @return Definition|null
     */
    public static function of(string $rule): ?array
    {
        if (!isset(self::RULES[$rule])) {
            return null;
        }

        [$effect, $branch, $comparison] = self::RULES[$rule];

        return [
            'effect'     => $effect,
            'branch'     => $branch,
            'comparison' => $comparison,
            'arity'      => in_array($comparison, ['sent', 'values'], true) ? 2 : 1,
        ];
    }
}
