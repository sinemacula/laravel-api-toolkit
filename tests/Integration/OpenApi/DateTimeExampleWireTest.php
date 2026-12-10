<?php

declare(strict_types = 1);

namespace Tests\Integration\OpenApi;

use Carbon\CarbonInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Middleware\ParseApiQuery;
use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleDate;
use SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator;
use SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument;
use SineMacula\ApiToolkit\OpenApi\ExportOpenApiComponents;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use Tests\Fixtures\Models\Milestone;
use Tests\Fixtures\Models\Tag;
use Tests\Fixtures\OpenApi\MilestoneController;
use Tests\Fixtures\Resources\MilestoneResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\TestCase;

/**
 * Integration tests proving each date example of an exported response is the
 * value the response sends for a record holding the example date.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleDate::class)]
final class DateTimeExampleWireTest extends TestCase
{
    /** @var string The default timezone before the test */
    private string $timezone;

    /**
     * Map and route the milestone resource.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SchemaCompiler::clearCache();

        $this->timezone = date_default_timezone_get();

        Config::set('api-toolkit.resources.resource_map', [Milestone::class => MilestoneResource::class, Tag::class => TagResource::class]);

        Route::middleware([ParseApiQuery::class, SubstituteBindings::class])->get('milestones/{milestone}', [MilestoneController::class, 'show']);
    }

    /**
     * Restore the default timezone and date serializer.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        Date::serializeUsing(null);
        SchemaCompiler::clearCache();

        parent::tearDown();
    }

    /**
     * Provide each application timezone, with whether dates are serialized
     * through a global serializer.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function applicationProvider(): iterable
    {
        yield 'UTC' => ['UTC', false];
        yield 'Europe/Paris' => ['Europe/Paris', false];
        yield 'global serializer' => ['Europe/Paris', true];
    }

    /**
     * Test that every date example of the response is the value the response
     * sends for a record holding the example date, byte for byte.
     *
     * @param  string  $timezone
     * @param  bool  $serialized
     * @return void
     */
    #[DataProvider('applicationProvider')]
    public function testEveryDateExampleIsTheValueTheResponseSends(string $timezone, bool $serialized): void
    {
        date_default_timezone_set($timezone);
        Config::set('app.timezone', $timezone);

        if ($serialized) {
            Date::serializeUsing(static fn (CarbonInterface $date): string => $date->format(DATE_ATOM));
        }

        $document = $this->exportedDocument();
        $example  = $document['paths']['/milestones/{milestone}']['get']['responses']['200']['content']['application/json']['examples']['default']['value']['data'];
        $sent     = $this->getJson('/milestones/' . $this->seedMilestone())->assertOk()->json('data');

        self::assertIsArray($example);
        self::assertIsArray($sent);

        foreach (['due_on', 'reached_at', 'created_at', 'updated_on'] as $field) {
            self::assertSame($sent[$field], $example[$field], sprintf('The %s example is not the value sent.', $field));
        }

        $generator  = new ExampleGenerator(SchemaDocument::of($document));
        $properties = '/components/schemas/Milestone/properties';

        self::assertSame($sent['tags'][0]['pivot']['tagged_at'], $this->nodeExample($generator, $properties . '/tags/items/allOf/1/properties/pivot/properties/tagged_at'));
        self::assertSame($sent['aggregates']['last_tagged_at'], $this->nodeExample($generator, $properties . '/aggregates/properties/last_tagged_at'));
    }

    /**
     * Create the milestones and their tags.
     *
     * @return void
     */
    #[\Override]
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::dropIfExists('milestones');
        Schema::create('milestones', static function (Blueprint $table): void {
            $table->id();
            $table->date('due_on');
            $table->dateTime('reached_at');
            $table->timestamps();
        });

        Schema::dropIfExists('milestone_tag');
        Schema::create('milestone_tag', static function (Blueprint $table): void {
            $table->unsignedBigInteger('milestone_id');
            $table->unsignedBigInteger('tag_id');
            $table->timestamp('tagged_at');
            $table->primary(['milestone_id', 'tag_id']);
        });
    }

    /**
     * Store a milestone and its tag at the example date.
     *
     * @return int
     */
    private function seedMilestone(): int
    {
        $date      = '2025-01-01 00:00:00';
        $milestone = Milestone::query()->create(['due_on' => '2025-01-01', 'reached_at' => $date, 'created_at' => $date, 'updated_at' => $date]);

        $milestone->tags()->attach(Tag::query()->forceCreate(['name' => 'launch', 'created_at' => $date]), ['tagged_at' => $date]);

        return $milestone->id;
    }

    /**
     * Export the document, decoded as JSON.
     *
     * @return array<string, mixed>
     */
    private function exportedDocument(): array
    {
        assert($this->app !== null);

        $document = $this->app->make(ExportOpenApiComponents::class)->export()->document;

        /** @var array<string, mixed> */
        return json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Generate the example of the schema node at a JSON pointer, as any example
     * holding the node carries it.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator  $generator
     * @param  string  $pointer
     * @return mixed
     */
    private function nodeExample(ExampleGenerator $generator, string $pointer): mixed
    {
        $examples = $generator->generate($pointer, ExampleScope::RESPONSE);

        self::assertIsArray($examples);

        return $examples['default']['value'];
    }
}
