<?php

declare(strict_types = 1);

namespace Tests\Feature\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\Http\Resources\Concerns\DerivesTabularSchema;
use SineMacula\ApiToolkit\Http\Resources\Concerns\ValueResolver;
use SineMacula\ApiToolkit\OpenApi\Builder\EnumSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\Repositories\Concerns\AttributeSetter;
use SineMacula\ApiToolkit\Repositories\Criteria\Concerns\FilterValueGuard;
use SineMacula\ApiToolkit\Repositories\Criteria\Concerns\PureEnumFilterValue;
use SineMacula\ApiToolkit\Validation\Rules\PureEnum;
use SineMacula\Exporter\ExporterServiceProvider;
use Tests\Concerns\RegistersApiExceptionHandler;
use Tests\Fixtures\Controllers\DeviceController;
use Tests\Fixtures\Enums\Platform;
use Tests\Fixtures\Input\DevicePayload;
use Tests\Fixtures\Models\Device;
use Tests\Fixtures\Repositories\DeviceRepository;
use Tests\Fixtures\Resources\DeviceResource;
use Tests\TestCase;

/**
 * Feature tests for a pure enum's wire name, in either letter case, across a
 * read, a filter, a write, an export and the exported document.
 *
 * Eloquent stores the declared case name, so every surface a client sees must
 * translate it the same way for a value read to be sent back unchanged.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ValueResolver::class)]
#[CoversClass(FilterValueGuard::class)]
#[CoversClass(PureEnumFilterValue::class)]
#[CoversClass(PureEnum::class)]
#[CoversClass(AttributeSetter::class)]
#[CoversClass(EnumSchemaBuilder::class)]
#[CoversTrait(DerivesTabularSchema::class)]
#[Group('exporter')]
final class PureEnumRoundTripTest extends TestCase
{
    use RegistersApiExceptionHandler;

    /** @var string The setting naming the letter case of pure enum values */
    private const string SETTING = 'api-toolkit.enums.pure_case';

    /** @var list<string> The platform wire names in lower case, in declaration order */
    private const array LOWER = ['web', 'mobile_app', 'desktop'];

    /** @var list<string> The platform wire names in upper case, in declaration order */
    private const array UPPER = ['WEB', 'MOBILE_APP', 'DESKTOP'];

    /**
     * Register the device routes and seed a device on each of two platforms.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerApiExceptionHandler();

        Route::middleware(ParseApiQuery::class)->get('/devices', [DeviceController::class, 'index']);

        Route::get('/devices/export', static fn (): AnonymousResourceCollection => DeviceResource::collection(Device::query()->orderBy('id')->get()));

        Route::post('/devices', static function (Request $request, DeviceRepository $repository): DeviceResource {

            $device = new Device;

            $repository->persist($device, DevicePayload::from($request)->toArray());

            return new DeviceResource($device);
        });

        Device::create(['name' => 'Browser', 'platform' => Platform::WEB]);
        Device::create(['name' => 'Phone', 'platform' => Platform::MOBILE_APP]);
    }

    /**
     * Provide each letter case with the wire names it sends.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function letterCaseProvider(): iterable
    {
        yield 'lower' => ['lower', self::LOWER];
        yield 'upper' => ['upper', self::UPPER];
    }

    /**
     * Test that a stored case name is read as its wire name.
     *
     * @param  string  $letterCase
     * @param  list<string>  $wireNames
     * @return void
     */
    #[DataProvider('letterCaseProvider')]
    public function testStoredCaseNameIsReadAsItsWireName(string $letterCase, array $wireNames): void
    {
        Config::set(self::SETTING, $letterCase);

        self::assertSame('MOBILE_APP', DB::table('devices')->where('name', 'Phone')->value('platform'));

        $this->getJson('/devices')
            ->assertOk()
            ->assertJsonPath('data.*.platform', [$wireNames[0], $wireNames[1]]);
    }

    /**
     * Provide each letter case with the wire names it sends and the names of
     * the other letter case, which it refuses.
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function otherSpellingProvider(): iterable
    {
        yield 'lower' => ['lower', self::LOWER, self::UPPER];
        yield 'upper' => ['upper', self::UPPER, self::LOWER];
    }

    /**
     * Test that a filter matches by wire name and refuses any other spelling.
     *
     * @param  string  $letterCase
     * @param  list<string>  $wireNames
     * @param  list<string>  $otherNames
     * @return void
     */
    #[DataProvider('otherSpellingProvider')]
    public function testFilterMatchesByWireNameAndRefusesAnyOtherSpelling(string $letterCase, array $wireNames, array $otherNames): void
    {
        Config::set(self::SETTING, $letterCase);

        $this->getJson('/devices?filters=' . urlencode(json_encode(['platform' => ['$in' => [$wireNames[0], $wireNames[1]]]], JSON_THROW_ON_ERROR)))
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Browser', 'Phone']);

        $this->getJson('/devices?filters=' . urlencode(json_encode(['platform' => $otherNames[1]], JSON_THROW_ON_ERROR)))
            ->assertStatus(422)
            ->assertJsonPath('error.meta', ['filters.platform' => [sprintf('The $eq condition on "platform" must be one of %s.', implode(', ', $wireNames))]]);
    }

    /**
     * Test that a wire name written through a payload is stored as the case
     * name and read back unchanged, while any other spelling is refused.
     *
     * @param  string  $letterCase
     * @param  list<string>  $wireNames
     * @param  list<string>  $otherNames
     * @return void
     */
    #[DataProvider('otherSpellingProvider')]
    public function testWireNameWrittenIsStoredAsTheCaseNameAndReadBack(string $letterCase, array $wireNames, array $otherNames): void
    {
        Config::set(self::SETTING, $letterCase);

        $this->postJson('/devices', ['name' => 'Workstation', 'platform' => $wireNames[2]])
            ->assertSuccessful()
            ->assertJsonPath('data.platform', $wireNames[2]);

        self::assertSame('DESKTOP', DB::table('devices')->where('name', 'Workstation')->value('platform'));

        $this->getJson('/devices?filters=' . urlencode(json_encode(['platform' => $wireNames[2]], JSON_THROW_ON_ERROR)))
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Workstation']);

        $this->postJson('/devices', ['name' => 'Kiosk', 'platform' => $otherNames[2]])->assertStatus(422);
    }

    /**
     * Test that an export cell holds the wire name.
     *
     * @param  string  $letterCase
     * @param  list<string>  $wireNames
     * @param  list<string>  $otherNames
     * @return void
     */
    #[DataProvider('otherSpellingProvider')]
    public function testExportCellHoldsTheWireName(string $letterCase, array $wireNames, array $otherNames): void
    {
        Config::set(self::SETTING, $letterCase);

        $response = $this->get('/devices/export', ['Accept' => 'text/csv']);

        $response->assertOk();

        $content = $response->streamedContent();

        self::assertStringContainsString($wireNames[1], $content);
        self::assertStringNotContainsString($otherNames[1], $content);
    }

    /**
     * Test that the exported enum component and response example list the
     * values the endpoint sends.
     *
     * @param  string  $letterCase
     * @param  list<string>  $wireNames
     * @return void
     */
    #[DataProvider('letterCaseProvider')]
    public function testExportedComponentListsTheValuesTheEndpointSends(string $letterCase, array $wireNames): void
    {
        Config::set(self::SETTING, $letterCase);
        Config::set('api-toolkit.resources.resource_map', [Device::class => DeviceResource::class]);

        $sent = $this->getJson('/devices')->assertOk()->json('data.*.platform');

        $exported = app(ExportOpenApiComponents::class)->export()->document;
        $document = json_decode(json_encode($exported, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $example  = $document['paths']['/devices']['get']['responses'][200]['content']['application/json']['examples']['Length-aware page']['value'];

        self::assertSame($wireNames, $document['components']['schemas']['Platform']['enum']);
        self::assertSame([$wireNames[0], $wireNames[1]], $sent);
        self::assertSame($wireNames[0], $example['data'][0]['platform']);
    }

    /**
     * Register the exporter service provider alongside the toolkit.
     *
     * @param  mixed  $app
     * @return array<int, class-string>
     */
    #[\Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ExporterServiceProvider::class,
        ];
    }
}
