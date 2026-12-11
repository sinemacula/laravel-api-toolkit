<?php

declare(strict_types = 1);

namespace Tests\Unit\Config;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\AudiencePosture;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;
use Tests\Concerns\ReadsSettings;
use Tests\Fixtures\Enums\AppErrorCode;
use Tests\Fixtures\Enums\SerialisedStatus;
use Tests\Fixtures\Enums\UserStatus;
use Tests\TestCase;

/**
 * Tests for the typed OpenAPI specification extension settings.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(OpenApiExtensionSettings::class)]
final class OpenApiExtensionSettingsTest extends TestCase
{
    use ReadsSettings;

    /**
     * Test that every kind of JSON value an extension may hold is read as
     * given, down to the deepest nesting the export can write.
     *
     * @return void
     */
    public function testInfoExtensionsKeepEveryJsonValueAsGiven(): void
    {
        $extensions = [
            'x-null'   => null,
            'x-bool'   => false,
            'x-int'    => 7,
            'x-float'  => 1.5,
            'x-string' => 'Acme',
            'x-list'   => ['a', 1, null],
            'x-map'    => ['logo' => ['url' => '/logo.png', 'sizes' => [16, 32]]],
            'x-array'  => [],
            'x-object' => (object) ['theme' => (object) ['dark' => true], 'tags' => []],
            'x-empty'  => (object) [],
            'x-deep'   => self::nested(508),
        ];

        Config::set('api-toolkit.openapi.info_extensions', $extensions);

        self::assertSame($extensions, OpenApiExtensionSettings::infoExtensions());
    }

    /**
     * Provide malformed info extensions, with the message each fails with.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedInfoExtensionsProvider(): iterable
    {
        $names  = 'The api-toolkit.openapi.info_extensions setting must be a map keyed by extension names starting with x-; [%s] given.';
        $values = 'The api-toolkit.openapi.info_extensions.x-a setting must be plain JSON data: null, scalars, arrays and stdClass objects JSON can encode; [%s] given.';
        $object = new \stdClass;
        $array  = [];

        $object->self  = $object;
        $array['self'] = &$array;

        yield 'not an array' => ['x-logo', 'The api-toolkit.openapi.info_extensions setting must be an array; [\'x-logo\'] given.'];
        yield 'a name without the prefix' => [['logo' => 'x'], sprintf($names, '\'logo\'')];
        yield 'an upper-case prefix' => [['X-Logo' => 'x'], sprintf($names, '\'X-Logo\'')];
        yield 'a prefix not at the start' => [['prefix-x-logo' => 'x'], sprintf($names, '\'prefix-x-logo\'')];
        yield 'a list' => [['x'], sprintf($names, '0')];
        yield 'a name that is not UTF-8' => [["x-\xff" => 'x'], sprintf($names, "'x-\xff'")];
        yield 'not a number' => [['x-a' => NAN], sprintf($values, 'NAN')];
        yield 'an infinite number' => [['x-a' => INF], sprintf($values, 'INF')];
        yield 'a nested infinite number' => [['x-a' => ['b' => [NAN]]], sprintf($values, 'array')];
        yield 'a nested string that is not UTF-8' => [['x-a' => ['b' => "\xff"]], sprintf($values, 'array')];
        yield 'a nested key that is not UTF-8' => [['x-a' => ["\xff" => 1]], sprintf($values, 'array')];
        yield 'a nested key starting with a null byte' => [['x-a' => ["\0b" => 1]], sprintf($values, 'array')];
        yield 'a resource' => [['x-a' => STDERR], sprintf($values, 'resource (stream)')];
        yield 'a closure' => [['x-a' => static fn (): int => 1], sprintf($values, \Closure::class)];
        yield 'an enum' => [['x-a' => AudiencePosture::ALLOWLIST], sprintf($values, AudiencePosture::class)];
        yield 'a serialisable enum' => [['x-a' => SerialisedStatus::ACTIVE], sprintf($values, SerialisedStatus::class)];
        yield 'an object other than a plain one' => [['x-a' => new \ArrayObject], sprintf($values, \ArrayObject::class)];
        yield 'an object extending a plain one' => [['x-a' => new class extends \stdClass {}], sprintf($values, 'stdClass@anonymous')];
        yield 'an object before a scalar in an array' => [['x-a' => [new \ArrayObject, 1]], sprintf($values, 'array')];
        yield 'a closure in a plain object' => [['x-a' => (object) ['b' => static fn (): int => 1]], sprintf($values, \stdClass::class)];
        yield 'a plain object holding itself' => [['x-a' => $object], sprintf($values, \stdClass::class)];
        yield 'an array holding itself' => [['x-a' => $array], sprintf($values, 'array')];
    }

    /**
     * Test that malformed info extensions fail naming the key.
     *
     * @param  mixed  $extensions
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedInfoExtensionsProvider')]
    public function testInfoExtensionsRefuseMalformedEntries(mixed $extensions, string $message): void
    {
        Config::set('api-toolkit.openapi.info_extensions', $extensions);

        $this->assertRefused(OpenApiExtensionSettings::infoExtensions(...), $message);
    }

    /**
     * Test that an extension value nested deeper than the export can write
     * fails.
     *
     * @return void
     */
    public function testInfoExtensionsRefuseAValueNestedTooDeep(): void
    {
        Config::set('api-toolkit.openapi.info_extensions', ['x-a' => self::nested(509)]);

        $this->assertRefused(
            OpenApiExtensionSettings::infoExtensions(...),
            'The api-toolkit.openapi.info_extensions.x-a setting must be plain JSON data: null, scalars, arrays and stdClass objects JSON can'
            . ' encode; [array] given.',
        );
    }

    /**
     * Test that a map checked under another setting is returned as given, and a
     * refusal names that setting.
     *
     * @return void
     */
    public function testCheckedNamesTheGivenSetting(): void
    {
        $key = 'api-toolkit.openapi.audiences.partner.info_extensions';

        self::assertSame(['x-logo' => ['url' => '/partner.png']], OpenApiExtensionSettings::checked($key, ['x-logo' => ['url' => '/partner.png']]));

        $this->assertRefused(
            static fn (): array => OpenApiExtensionSettings::checked($key, ['x-logo' => INF]),
            'The api-toolkit.openapi.audiences.partner.info_extensions.x-logo setting must be plain JSON data: null, scalars, arrays and stdClass'
            . ' objects JSON can encode; [INF] given.',
        );
    }

    /**
     * Test that the tag extensions are read as a map of tag names to
     * extensions, numeric tag names included.
     *
     * @return void
     */
    public function testTagExtensionsAcceptAMapOfMaps(): void
    {
        $extensions = ['Users' => ['x-displayName' => 'People', 'x-icon' => null], 0 => ['x-order' => 1], 2024 => ['x-archived' => true]];

        Config::set('api-toolkit.openapi.tag_extensions', $extensions);

        self::assertSame($extensions, OpenApiExtensionSettings::tagExtensions());
    }

    /**
     * Provide malformed tag extensions, with the message each fails with.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedTagExtensionsProvider(): iterable
    {
        yield 'not an array' => ['Users', 'The api-toolkit.openapi.tag_extensions setting must be an array; [\'Users\'] given.'];
        yield 'an empty tag name' => [
            ['Users' => ['x-a' => 1], '' => ['x-a' => 1]],
            'The api-toolkit.openapi.tag_extensions setting must be a map keyed by non-empty tag names; [\'\'] given.',
        ];
        yield 'extensions that are not an array' => [['Users'], 'The api-toolkit.openapi.tag_extensions.0 setting must be an array; [\'Users\'] given.'];
        yield 'no extensions' => [
            ['Users' => ['x-a' => 1], 'Posts' => []],
            'The api-toolkit.openapi.tag_extensions.Posts setting must be a non-empty map of extension names to values; [array] given.',
        ];
        yield 'a name without the prefix' => [
            ['Users' => ['displayName' => 'People']],
            'The api-toolkit.openapi.tag_extensions.Users setting must be a map keyed by extension names starting with x-; [\'displayName\'] given.',
        ];
        yield 'a value that cannot be encoded' => [
            ['Users' => ['x-a' => 1], 'Posts' => ['x-weight' => INF]],
            'The api-toolkit.openapi.tag_extensions.Posts.x-weight setting must be plain JSON data: null, scalars, arrays and stdClass objects JSON'
            . ' can encode; [INF] given.',
        ];
    }

    /**
     * Test that malformed tag extensions fail naming the key.
     *
     * @param  mixed  $extensions
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedTagExtensionsProvider')]
    public function testTagExtensionsRefuseMalformedEntries(mixed $extensions, string $message): void
    {
        Config::set('api-toolkit.openapi.tag_extensions', $extensions);

        $this->assertRefused(OpenApiExtensionSettings::tagExtensions(...), $message);
    }

    /**
     * Test that the error code groups map error-code enums to configured
     * groups, a numeric group named as a string however it is written.
     *
     * @return void
     */
    public function testErrorCodeGroupsMapErrorCodeEnumsToConfiguredGroups(): void
    {
        Config::set('api-toolkit.openapi.tag_groups', ['Billing' => ['Orders'], 2024 => ['Reports']]);
        Config::set('api-toolkit.openapi.error_code_groups', [ErrorCode::class => 2024, AppErrorCode::class => 'Billing']);

        self::assertSame([ErrorCode::class => '2024', AppErrorCode::class => 'Billing'], OpenApiExtensionSettings::errorCodeGroups());
    }

    /**
     * Test that an enum key written with a leading backslash is read as the
     * enum's class name, and that two enums may share a group.
     *
     * @return void
     */
    public function testErrorCodeGroupsReadALeadingBackslashAsTheClassName(): void
    {
        Config::set('api-toolkit.openapi.tag_groups', ['Billing' => ['Orders']]);
        Config::set('api-toolkit.openapi.error_code_groups', ['\\' . ErrorCode::class => 'Billing', AppErrorCode::class => 'Billing']);

        self::assertSame([ErrorCode::class => 'Billing', AppErrorCode::class => 'Billing'], OpenApiExtensionSettings::errorCodeGroups());
    }

    /**
     * Provide malformed error code groups, with the message each fails with.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedErrorCodeGroupProvider(): iterable
    {
        $keys  = 'The api-toolkit.openapi.error_code_groups setting must be a map keyed by enums implementing SineMacula\ApiToolkit\Contracts\ErrorCodeInterface; [%s] given.';
        $group = 'The api-toolkit.openapi.error_code_groups.%s setting must be a group in api-toolkit.openapi.tag_groups; [%s] given.';

        yield 'a list' => [['Billing'], sprintf($keys, '0')];
        yield 'a class that is not an enum' => [[ErrorDescriptor::class => 'Billing'], sprintf($keys, '\'' . ErrorDescriptor::class . '\'')];
        yield 'an enum of no error code' => [[UserStatus::class => 'Billing'], sprintf($keys, '\'' . UserStatus::class . '\'')];
        yield 'an unconfigured group' => [[AppErrorCode::class => 'Shipping'], sprintf($group, AppErrorCode::class, '\'Shipping\'')];
        yield 'a group that is not a name' => [[AppErrorCode::class => ['Billing']], sprintf($group, AppErrorCode::class, 'array')];
        yield 'one enum named twice' => [
            [AppErrorCode::class => 'Billing', '\\' . AppErrorCode::class => 'Platform'],
            'The api-toolkit.openapi.error_code_groups setting must be a map naming each enum once; [\'\\' . AppErrorCode::class . '\'] given.',
        ];
    }

    /**
     * Test that malformed error code groups are refused, naming the key.
     *
     * @param  mixed  $groups
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedErrorCodeGroupProvider')]
    public function testErrorCodeGroupsRefuseMalformedEntries(mixed $groups, string $message): void
    {
        Config::set('api-toolkit.openapi.tag_groups', ['Billing' => ['Orders'], 'Platform' => ['Status']]);
        Config::set('api-toolkit.openapi.error_code_groups', $groups);

        $this->assertRefused(OpenApiExtensionSettings::errorCodeGroups(...), $message);
    }

    /**
     * Test that an enum key in another letter case is refused even once the
     * enum is loaded, when PHP would otherwise resolve it.
     *
     * @return void
     */
    public function testErrorCodeGroupsRefuseAnEnumInAnotherLetterCase(): void
    {
        $key = strtolower(AppErrorCode::class);

        self::assertTrue(enum_exists(AppErrorCode::class));
        self::assertTrue(enum_exists($key, false));

        Config::set('api-toolkit.openapi.tag_groups', ['Billing' => ['Orders']]);
        Config::set('api-toolkit.openapi.error_code_groups', [$key => 'Billing']);

        $this->assertRefused(
            OpenApiExtensionSettings::errorCodeGroups(...),
            sprintf('The api-toolkit.openapi.error_code_groups setting must be a map keyed by enums implementing %s; [\'%s\'] given.', ErrorCodeInterface::class, $key),
        );
    }

    /**
     * Return the settings class under test.
     *
     * @return class-string
     */
    #[\Override]
    protected static function settings(): string
    {
        return OpenApiExtensionSettings::class;
    }

    /**
     * Nest a value in the given number of arrays.
     *
     * @param  int  $depth
     * @return array<array-key, mixed>
     */
    private static function nested(int $depth): array
    {
        $value = [true];

        for ($level = 1; $level < $depth; $level++) {
            $value = [$value];
        }

        return $value;
    }
}
