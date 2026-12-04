<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning\Rules;

use Illuminate\Validation\Rules\RequiredIf;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Requires a field from the given API version on, leaving it optional to older
 * versions.
 *
 * Validating it outside a versioned context fails rather than guess.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class RequiredFromVersion extends RequiredIf
{
    /**
     * Constructor.
     *
     * @param  string  $date
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(string $date)
    {
        VersioningSettings::registry()->get($date);

        parent::__construct(static fn (): bool => ApiVersion::current()->isAtLeast($date));
    }

    /**
     * Determine whether the given rules of one key, a list or a lone rule, hold
     * a rule requiring the key from an API version.
     *
     * @param  mixed  $rules
     * @return bool
     */
    public static function isAmong(mixed $rules): bool
    {
        foreach (is_array($rules) ? $rules : [$rules] as $rule) {
            if ($rule instanceof self) {
                return true;
            }
        }

        return false;
    }
}
