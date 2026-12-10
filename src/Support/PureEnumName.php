<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Support;

use Illuminate\Database\Eloquent\Casts\ArrayObject;
use Illuminate\Support\Collection;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Enums\LetterCase;

/**
 * Owns the wire form of a pure (unbacked) enum case: its case name in snake
 * case, in the configured letter case.
 *
 * Matched exactly, so only that spelling is accepted. Case names that collide
 * once converted fail loud.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class PureEnumName
{
    /** @var string The boundaries between words, keeping a run of capitals and digits whole */
    private const string WORD_BOUNDARY = '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z0-9])(?=[A-Z][a-z])/';

    /**
     * Return the wire name of the given enum case.
     *
     * @param  \UnitEnum  $case
     * @return string
     *
     * @throws \LogicException
     */
    public static function of(\UnitEnum $case): string
    {
        $letterCase = HttpSettings::pureEnumCase();

        self::cases($case::class, $letterCase);

        return self::convert($case->name, $letterCase);
    }

    /**
     * Replace a pure enum case, or each one a list holds, with its wire name,
     * leaving any other value as it is.
     *
     * @param  mixed  $value
     * @return mixed
     *
     * @throws \LogicException
     */
    public static function encode(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Collection  => $value->map(self::encodeCase(...)),
            $value instanceof ArrayObject => new ArrayObject(array_map(self::encodeCase(...), $value->getArrayCopy()), $value->getFlags()),
            is_array($value)              => array_map(self::encodeCase(...), $value),
            default                       => self::encodeCase($value),
        };
    }

    /**
     * Resolve the case of the given enum whose wire name is exactly the value,
     * or null when no case matches.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @param  string  $value
     * @return \UnitEnum|null
     *
     * @throws \LogicException
     */
    public static function tryFrom(string $enum, string $value): ?\UnitEnum
    {
        return self::cases($enum, HttpSettings::pureEnumCase())[$value] ?? null;
    }

    /**
     * Map each wire name of the enum to its case, failing when two cases share
     * a wire name.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @param  \SineMacula\ApiToolkit\Enums\LetterCase  $letterCase
     * @return array<string, \UnitEnum>
     *
     * @throws \LogicException
     */
    private static function cases(string $enum, LetterCase $letterCase): array
    {
        $cases = [];

        foreach ($enum::cases() as $case) {

            $name = self::convert($case->name, $letterCase);

            if (isset($cases[$name])) {
                throw new \LogicException(sprintf('The cases %s and %s of %s share the wire name "%s"', $cases[$name]->name, $case->name, $enum, $name));
            }

            $cases[$name] = $case;
        }

        return $cases;
    }

    /**
     * Replace a pure enum case with its wire name, leaving any other value as
     * it is.
     *
     * @param  mixed  $value
     * @return mixed
     *
     * @throws \LogicException
     */
    private static function encodeCase(mixed $value): mixed
    {
        return $value instanceof \UnitEnum && !$value instanceof \BackedEnum ? self::of($value) : $value;
    }

    /**
     * Convert a case name to snake case in the given letter case.
     *
     * @param  string  $name
     * @param  \SineMacula\ApiToolkit\Enums\LetterCase  $letterCase
     * @return string
     */
    private static function convert(string $name, LetterCase $letterCase): string
    {
        return $letterCase->apply(preg_replace(self::WORD_BOUNDARY, '_', $name) ?? $name);
    }
}
