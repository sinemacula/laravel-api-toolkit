<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use SineMacula\ApiToolkit\OpenApi\Attributes\Description;
use SineMacula\ApiToolkit\OpenApi\Attributes\Title;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaComponentName;
use SineMacula\ApiToolkit\OpenApi\Naming\SchemaTitle;
use SineMacula\ApiToolkit\Support\PureEnumName;

/**
 * Reads the documentation an enum declares for its component schema: its title,
 * description and cases.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class EnumDocumentation
{
    /**
     * Read the enum's declared title, else its component name in sentence case.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return string
     */
    public static function title(string $enum): string
    {
        return self::attribute(new \ReflectionEnum($enum), Title::class)->title
            ?? SchemaTitle::inSentenceCase(SchemaComponentName::fromClass($enum));
    }

    /**
     * Read the enum's declared description, if any.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return string|null
     */
    public static function description(string $enum): ?string
    {
        return self::attribute(new \ReflectionEnum($enum), Description::class)?->description;
    }

    /**
     * Resolve the JSON Schema type of the enum's wire values.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return string
     */
    public static function type(string $enum): string
    {
        $backing = (new \ReflectionEnum($enum))->getBackingType();

        return $backing instanceof \ReflectionNamedType && $backing->getName() === 'int' ? 'integer' : 'string';
    }

    /**
     * List the enum's cases in declaration order, each with its wire value and
     * declared description.
     *
     * @param  class-string<\UnitEnum>  $enum
     * @return list<array{name: string, value: int|string, description: string|null}>
     */
    public static function cases(string $enum): array
    {
        $cases = [];

        foreach ((new \ReflectionEnum($enum))->getCases() as $case) {
            $cases[] = [
                'name'        => $case->getName(),
                'value'       => $case instanceof \ReflectionEnumBackedCase ? $case->getBackingValue() : PureEnumName::of($case->getValue()),
                'description' => self::attribute($case, Description::class)?->description,
            ];
        }

        return $cases;
    }

    /**
     * Instantiate the given attribute declared on the reflected enum or case,
     * if any.
     *
     * @template TAttribute of object
     *
     * @param  \ReflectionEnum<\UnitEnum>|\ReflectionEnumUnitCase  $reflection
     * @param  class-string<TAttribute>  $attribute
     * @return TAttribute|null
     */
    private static function attribute(\ReflectionEnum|\ReflectionEnumUnitCase $reflection, string $attribute): ?object
    {
        $attributes = $reflection->getAttributes($attribute);

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }
}
