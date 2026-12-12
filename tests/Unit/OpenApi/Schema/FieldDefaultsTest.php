<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldDefaults;
use SineMacula\ApiToolkit\Services\Input\Payload;
use Tests\Fixtures\Enums\Magnitude;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\OpenApi\ParityFormRequest;
use Tests\Fixtures\OpenApi\ParityInput;
use Tests\TestCase;

/**
 * Tests for the writer of a payload's defaults onto its request body schema.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(FieldDefaults::class)]
final class FieldDefaultsTest extends TestCase
{
    /**
     * Test that each default is written onto its property as the body carries
     * it, an enum case as its wire value.
     *
     * @return void
     */
    public function testWritesEachDefaultInItsWireForm(): void
    {
        Config::set('api-toolkit.enums.pure_case', 'upper');

        $defaults = [
            'enabled'   => true,
            'archived'  => false,
            'count'     => 0,
            'label'     => '',
            'codes'     => ['a', 'b'],
            'magnitude' => -3,
            'platform'  => 'MOBILE_APP',
            'platforms' => ['WEB', 'MOBILE_APP'],
        ];

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $this->apply(['properties' => array_map(static fn (): array => ['type' => 'string'], $defaults)])['properties'];

        self::assertSame($defaults, array_map(static fn (array $property): mixed => $property['default'], $properties));
    }

    /**
     * Test that an empty array is written as an empty object only where the
     * property admits an object but not a list.
     *
     * @param  array<int, string>|string|null  $type
     * @param  string  $default
     * @return void
     */
    #[TestWith(['object', '{}'])]
    #[TestWith([['object', 'null'], '{}'])]
    #[TestWith(['array', '[]'])]
    #[TestWith([['object', 'array'], '[]'])]
    #[TestWith([null, '[]'])]
    public function testWritesAnEmptyArrayAsAnObjectOnlyWhereNoListIsAdmitted(array|string|null $type, string $default): void
    {
        $schema = $this->apply(['properties' => ['settings' => $type === null ? [] : ['type' => $type]]]);

        self::assertSame($default, json_encode($schema['properties']['settings']['default'], JSON_THROW_ON_ERROR));
    }

    /**
     * Test that a keyed default keeps its entries on an object property, an
     * enum case among them as its wire value.
     *
     * @return void
     */
    public function testWritesAKeyedDefaultWithItsEntries(): void
    {
        $schema = $this->apply(['properties' => ['preferences' => ['type' => 'object']]]);

        self::assertSame('{"theme":"dark","platform":"web"}', json_encode($schema['properties']['preferences']['default'], JSON_THROW_ON_ERROR));
    }

    /**
     * Provide properties a default is never written onto.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unwrittenProvider(): iterable
    {
        yield 'a null default' => [['properties' => ['note' => ['type' => ['string', 'null']]]]];
        yield 'a required property' => [['properties' => ['name' => ['type' => 'string']], 'required' => ['name']]];
        yield 'a prohibited property' => [['properties' => ['secret' => false]]];
        yield 'a property its rules do not declare' => [['properties' => ['title' => ['type' => 'string']]]];
    }

    /**
     * Test that a null default, a required or prohibited property and one with
     * no default are left as they are.
     *
     * @param  array<string, mixed>  $schema
     * @return void
     */
    #[DataProvider('unwrittenProvider')]
    public function testLeavesAPropertyNoDefaultApplies(array $schema): void
    {
        self::assertSame($schema, $this->apply($schema));
    }

    /**
     * Test that a source other than a payload is left as it is, since it holds
     * no property defaults.
     *
     * @param  string  $source
     * @return void
     */
    #[TestWith([ParityInput::class])]
    #[TestWith([ParityFormRequest::class])]
    public function testLeavesTheSchemaOfASourceOtherThanAPayload(string $source): void
    {
        $schema = ['type' => 'object', 'properties' => ['tags' => ['type' => 'array']]];

        self::assertSame($schema, (new FieldDefaults)->apply($schema, $source));
    }

    /**
     * Test that a default that is an object other than an enum is refused,
     * naming the field and payload.
     *
     * @return void
     */
    public function testRefusesAnObjectDefaultOtherThanAnEnum(): void
    {
        $payload = $this->payload();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('The default of the field [context] on %s is an object other than an enum, which a request body cannot carry.', $payload));

        (new FieldDefaults)->apply(['properties' => ['context' => ['type' => 'object']]], $payload);
    }

    /**
     * Apply the defaults of the payload declaring every kind onto a schema.
     *
     * @param  array<string, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private function apply(array $schema): array
    {
        return (new FieldDefaults)->apply($schema, $this->payload());
    }

    /**
     * Return a payload declaring a default of every kind.
     *
     * @return class-string<\SineMacula\ApiToolkit\Services\Input\Payload>
     */
    private function payload(): string
    {
        $payload = new class extends Payload {
            /**
             * Create a new instance with a default of every kind.
             *
             * @param  bool  $enabled
             * @param  bool  $archived
             * @param  int  $count
             * @param  string  $label
             * @param  list<string>  $codes
             * @param  \Tests\Fixtures\Enums\Magnitude  $magnitude
             * @param  \Tests\Fixtures\Enums\Platform  $platform
             * @param  list<\Tests\Fixtures\Enums\Platform>  $platforms
             * @param  array<string, mixed>  $settings
             * @param  array<string, mixed>  $preferences
             * @param  string|null  $note
             * @param  string  $name
             * @param  string  $secret
             * @param  object  $context
             */
            public function __construct(

                /** An enabled flag defaulting to true. */
                public readonly bool $enabled = true,

                /** An archived flag defaulting to false. */
                public readonly bool $archived = false,

                /** A count defaulting to zero. */
                public readonly int $count = 0,

                /** A label defaulting to the empty string. */
                public readonly string $label = '',

                /** A list of codes. */
                public readonly array $codes = ['a', 'b'],

                /** A backed enum case. */
                public readonly Magnitude $magnitude = Magnitude::NEGATIVE,

                /** A pure enum case. */
                public readonly Platform $platform = Platform::MOBILE_APP,

                /** A list of pure enum cases. */
                public readonly array $platforms = [Platform::WEB, Platform::MOBILE_APP],

                /** An empty array. */
                public readonly array $settings = [],

                /** A keyed array. */
                public readonly array $preferences = ['theme' => 'dark', 'platform' => Platform::WEB],

                /** A note left unchanged when omitted. */
                public readonly ?string $note = null,

                /** A name its rules always require. */
                public readonly string $name = 'Untitled',

                /** A secret its rules prohibit. */
                public readonly string $secret = 'hidden',

                /** An object other than an enum. */
                public readonly object $context = new \stdClass,
            ) {}
        };

        return $payload::class;
    }
}
