<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;

/**
 * A class a DefinesSchema schema references, exported as a $ref to the
 * component of the registered resource, DefinesSchema or enum it names.
 *
 * An enum reference narrowed by only() or except() lists the values it accepts
 * in an enum beside its $ref, as a narrowed request field does.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class SchemaReference
{
    /** The message for a reference naming no class */
    private const string MISSING_CLASS_MESSAGE = 'A schema reference must name a class or an enum, "%s" given';

    /** The message for narrowing a reference to a class that is not an enum */
    private const string NOT_AN_ENUM_MESSAGE = 'Only an enum reference is narrowed to cases, [%s] is not an enum';

    /** The message for narrowing an enum reference to a value not its case */
    private const string FOREIGN_CASE_MESSAGE = 'Only a case of [%s] narrows its reference, [%s] given';

    /**
     * Constructor.
     *
     * @param  class-string  $class
     * @param  array<array-key, \UnitEnum>  $only
     * @param  array<array-key, \UnitEnum>  $except
     */
    private function __construct(

        /** The class the reference names. */
        public string $class,

        /** The cases the reference accepts, restricting nothing when empty. */
        private array $only = [],

        /** The cases the reference refuses, unless it names cases it accepts. */
        private array $except = [],
    ) {}

    /**
     * Reference the given class or enum.
     *
     * @param  string  $class
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public static function to(string $class): self
    {
        if (!class_exists($class)) {
            throw new \InvalidArgumentException(sprintf(self::MISSING_CLASS_MESSAGE, $class));
        }

        return new self($class);
    }

    /**
     * Narrow the enum reference to the given cases.
     *
     * @param  array<array-key, \UnitEnum>|\Illuminate\Contracts\Support\Arrayable<covariant array-key, covariant \UnitEnum>|\UnitEnum  $cases
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public function only(mixed $cases): self
    {
        return new self($this->class, $this->narrowed($cases), $this->except);
    }

    /**
     * Narrow the enum reference to every case but the given ones.
     *
     * @param  array<array-key, \UnitEnum>|\Illuminate\Contracts\Support\Arrayable<covariant array-key, covariant \UnitEnum>|\UnitEnum  $cases
     * @return self
     *
     * @throws \InvalidArgumentException
     */
    public function except(mixed $cases): self
    {
        return new self($this->class, $this->only, $this->narrowed($cases));
    }

    /**
     * List the cases the reference accepts in declaration order, or null when
     * it is not narrowed.
     *
     * @return list<\UnitEnum>|null
     */
    public function cases(): ?array
    {
        if ($this->only === [] && $this->except === []) {
            return null;
        }

        /** @var class-string<\UnitEnum> $enum */
        $enum = $this->class;

        return array_values(array_filter(
            $enum::cases(),
            fn (\UnitEnum $case): bool => $this->only !== [] ? in_array($case, $this->only, true) : !in_array($case, $this->except, true),
        ));
    }

    /**
     * Resolve the given cases of the referenced enum.
     *
     * @param  mixed  $cases
     * @return array<array-key, \UnitEnum>
     *
     * @throws \InvalidArgumentException
     */
    private function narrowed(mixed $cases): array
    {
        if (!enum_exists($this->class)) {
            throw new \InvalidArgumentException(sprintf(self::NOT_AN_ENUM_MESSAGE, $this->class));
        }

        $cases = $cases instanceof Arrayable ? $cases->toArray() : Arr::wrap($cases);

        foreach ($cases as $case) {
            if (!$case instanceof $this->class) {
                $given = $case instanceof \UnitEnum ? $case::class . '::' . $case->name : get_debug_type($case);

                throw new \InvalidArgumentException(sprintf(self::FOREIGN_CASE_MESSAGE, $this->class, $given));
            }
        }

        /** @var array<array-key, \UnitEnum> $cases */
        return $cases;
    }
}
