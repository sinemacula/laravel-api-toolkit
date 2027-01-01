<?php

declare(strict_types = 1);

namespace Tests;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\EventFake;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use SineMacula\ApiToolkit\ApiServiceProvider;
use SineMacula\ApiToolkit\Cache\MetadataCacheWriter;
use SineMacula\ApiToolkit\Http\Resources\Batching\BatchReach;
use SineMacula\ApiToolkit\Http\Resources\Concerns\EagerLoadPlanner;
use SineMacula\ApiToolkit\Http\Resources\Concerns\FieldResolver;
use SineMacula\ApiToolkit\Http\Resources\Concerns\PivotColumns;
use SineMacula\ApiToolkit\Http\Resources\Concerns\ValueResolver;
use SineMacula\ApiToolkit\Runtime\RuntimeContext;
use SineMacula\ApiToolkit\Schema\FieldColumnMapper;
use SineMacula\ApiToolkit\Schema\Introspection\SchemaIntrospector;
use SineMacula\ApiToolkit\Schema\SchemaCompiler;
use SineMacula\ApiToolkit\Search\IndexProof;
use SineMacula\ApiToolkit\Search\SearchPlan;
use Tests\Fixtures\Support\FunctionOverrides;
use Tests\Fixtures\Support\UnreachableCacheStore;

/**
 * Base test case for the API toolkit package.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    /** @var string|null The per-test isolated file-cache directory, if one was provisioned. */
    private ?string $fileCachePath = null;

    /** @var string|null The per-test isolated bootstrap directory, if one was provisioned. */
    private ?string $bootstrapPath = null;

    /** @var array<int, string> Toolkit cache keys whose value does not read back without its classes */
    private array $unreadableCacheWrites = [];

    /**
     * Set up the testing environment, failing any lazy load on a model fetched
     * in a multi-row result.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Model::preventLazyLoading();
    }

    /**
     * Fail the test when a toolkit cache write would not read back with every
     * class refused, as Laravel's serializable_classes default does.
     *
     * Writes recorded by an event fake are checked here, since the fake keeps
     * them from the listener.
     *
     * @return void
     */
    #[\Override]
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $events = Event::getFacadeRoot();

        if ($events instanceof EventFake) {
            $events->dispatched(KeyWritten::class)->each(function (mixed $arguments): void {
                if (!is_array($arguments) || !$arguments[0] instanceof KeyWritten) {
                    return;
                }

                $this->recordUnreadableCacheWrite($arguments[0]);
            });
        }

        if ($this->unreadableCacheWrites === []) {
            return;
        }

        static::fail('These cache entries do not read back with serializable classes disabled: ' . implode(', ', array_unique($this->unreadableCacheWrites)));
    }

    /**
     * Clean up the testing environment before the next test.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        FunctionOverrides::reset();

        // Clear every process-static cache, worker-lifetime ones included
        FieldResolver::clearCache();
        ValueResolver::clearCache();
        PivotColumns::clearCache();
        EagerLoadPlanner::clearCache();
        SchemaCompiler::clearCache();
        FieldColumnMapper::clearCache();
        BatchReach::clearCache();
        SearchPlan::clearCache();
        IndexProof::clearCache();
        SchemaIntrospector::clearCache();
        MetadataCacheWriter::reset();
        RuntimeContext::reset();

        Model::preventLazyLoading(false);

        Relation::morphMap([], false);
        Relation::requireMorphMap(false);

        if ($this->fileCachePath !== null) {
            (new Filesystem)->deleteDirectory($this->fileCachePath);
        }

        if ($this->bootstrapPath !== null) {
            (new Filesystem)->deleteDirectory($this->bootstrapPath);
            $this->bootstrapPath = null;
        }

        parent::tearDown();
    }

    /**
     * Return the key the store holds the given metadata key under.
     *
     * @param  string  $key
     * @return string
     */
    protected function metadataStorageKey(string $key): string
    {
        /** @var \SineMacula\ApiToolkit\Cache\MetadataCacheWriter $writer */
        $writer = $this->app->make(MetadataCacheWriter::class); // @phpstan-ignore method.nonObject

        return $writer->storageKey($key);
    }

    /**
     * Point the application at a bootstrap directory of its own, so parallel
     * processes never share a compiled file.
     *
     * @return string
     */
    protected function useIsolatedBootstrapPath(): string
    {
        assert($this->app !== null);

        $this->bootstrapPath = sys_get_temp_dir() . '/api-toolkit-bootstrap-' . getmypid() . '-' . uniqid('', true);

        mkdir($this->bootstrapPath . '/cache', 0o755, true);

        $this->app->useBootstrapPath($this->bootstrapPath);

        return $this->bootstrapPath;
    }

    /**
     * Write the given PHP source as the compiled resource map.
     *
     * @param  string  $php
     * @return string
     */
    protected function writeCompiledResources(string $php): string
    {
        assert($this->app !== null);

        $path = $this->app->bootstrapPath('cache/api-toolkit-resources.php');

        file_put_contents($path, $php);

        return $path;
    }

    /**
     * Write the given map as the compiled resource catalogue, its resources the
     * map's values.
     *
     * @param  array<class-string, class-string>  $map
     * @return string
     */
    protected function writeCompiledMap(array $map): string
    {
        $catalogue = ['bindings' => $map, 'resources' => array_values(array_unique($map)), 'additional' => []];

        return $this->writeCompiledResources('<?php return ' . var_export($catalogue, true) . ';');
    }

    /**
     * Make the default cache store one whose every operation throws.
     *
     * @param  \Throwable|null  $failure
     * @return void
     */
    protected function useUnreachableCacheStore(?\Throwable $failure = null): void
    {
        assert($this->app !== null);

        UnreachableCacheStore::install($this->app, $failure);
    }

    /**
     * Run the given Artisan command as a pending command.
     *
     * @param  string  $command
     * @param  array<string, mixed>  $parameters
     * @return \Illuminate\Testing\PendingCommand
     */
    protected function pendingArtisan(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        assert($pending instanceof PendingCommand);

        return $pending;
    }

    /**
     * Point the default cache store at one that keeps nothing and rejects every
     * write.
     *
     * @return void
     */
    protected function useRejectingCacheStore(): void
    {
        Config::set('cache.stores.rejecting', ['driver' => 'null']);
        Config::set('cache.default', 'rejecting');
    }

    /**
     * Get the package providers.
     *
     * @param  mixed  $app
     * @return array<int, class-string>
     */
    #[\Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ApiServiceProvider::class,
        ];
    }

    /**
     * Define the environment setup.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    protected function defineEnvironment(mixed $app): void
    {
        /** @var \Illuminate\Config\Repository $config */
        $config = $app['config'];

        // Isolate the file cache so parallel mutant processes never share it
        $this->fileCachePath = sys_get_temp_dir() . '/api-toolkit-test-cache-' . getmypid() . '-' . uniqid('', true);
        $config->set('cache.stores.file.path', $this->fileCachePath);
        $config->set('cache.stores.file.lock_path', $this->fileCachePath);

        // Refuse cached classes on a serializing store, as production does.
        $config->set('cache.serializable_classes', false);
        $config->set('cache.stores.array.serialize', true);

        /** @var \Illuminate\Contracts\Events\Dispatcher $events */
        $events = $app['events'];

        $events->listen(KeyWritten::class, $this->recordUnreadableCacheWrite(...));

        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', $this->getDatabaseConnection());

        $config->set('api-toolkit.parser.alias', 'api.query');
        $config->set('api-toolkit.parser.register_middleware', false);
        $config->set('api-toolkit.resources.fixed_fields', ['id', '_type']);
        $config->set('api-toolkit.resources.enable_dynamic_morph_mapping', false);
        $config->set('api-toolkit.notifications.enable_logging', false);
    }

    /**
     * Define the database migrations.
     *
     * @return void
     */
    #[\Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->dropForeignKeyTables();
        $this->createUsersTable();
        $this->createOrganizationsTable();
        $this->createPostsTable();
        $this->createProfilesTable();
        $this->createTagsTable();
        $this->createPostTagTable();
        $this->createCountriesTable();
        $this->createCountryPostTable();
        $this->createLogsTable();
        $this->createArticlesTable();
        $this->createArticleTagTable();
        $this->createCommentsTable();
        $this->createDevicesTable();
        $this->createImportRowsTable();
        $this->createNotesTable();
        $this->createLabelablesTable();
        $this->createTypedWidgetsTable();
        $this->createEventsTable();
        $this->createReleasesTable();
        $this->createProjectsTable();
        $this->createProjectTagTable();
        $this->createGatheringsTable();
        $this->createSearchIndexes();
    }

    /**
     * Skip the database wipe, as there are no migrations to run and on a real
     * engine it would drop the tables this test has just created.
     *
     * @return void
     */
    protected function migrateDatabases(): void {}

    /**
     * Record a toolkit cache write whose value does not read back unchanged
     * with every class refused.
     *
     * Recorded before serializing, so a value that cannot be serialized at all
     * stays recorded.
     *
     * @param  \Illuminate\Cache\Events\KeyWritten  $event
     * @return void
     */
    private function recordUnreadableCacheWrite(KeyWritten $event): void
    {
        $prefix = Config::get('api-toolkit.cache.prefix', 'api-toolkit');

        if (!is_string($prefix) || !str_starts_with($event->key, $prefix . ':')) {
            return;
        }

        $this->unreadableCacheWrites[] = $event->key;

        if (unserialize(serialize($event->value), ['allowed_classes' => false]) !== $event->value) {
            return;
        }

        array_pop($this->unreadableCacheWrites);
    }

    /**
     * Get the database connection configuration from the DB_DRIVER environment
     * variable, defaulting to in-memory SQLite.
     *
     * @return array<string, mixed>
     *
     * @throws \UnexpectedValueException
     */
    private function getDatabaseConnection(): array
    {
        $driver = env('DB_DRIVER', 'sqlite');

        return match ($driver) {
            'mysql' => [
                'driver'    => 'mysql',
                'host'      => env('DB_HOST', '127.0.0.1'),
                'port'      => env('DB_PORT', '3306'),
                'database'  => env('DB_DATABASE', 'api_toolkit_test'),
                'username'  => env('DB_USERNAME', 'root'),
                'password'  => env('DB_PASSWORD', ''),
                'prefix'    => '',
                'charset'   => 'utf8mb4',
                'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
                'strict'    => true,
            ],
            'pgsql' => [
                'driver'   => 'pgsql',
                'host'     => env('DB_HOST', '127.0.0.1'),
                'port'     => env('DB_PORT', '5432'),
                'database' => env('DB_DATABASE', 'api_toolkit_test'),
                'username' => env('DB_USERNAME', 'postgres'),
                'password' => env('DB_PASSWORD', ''),
                'prefix'   => '',
                'charset'  => 'utf8',
            ],
            'sqlite' => [
                'driver'                  => 'sqlite',
                'database'                => ':memory:',
                'prefix'                  => '',
                'foreign_key_constraints' => true,
            ],
            default => throw new \UnexpectedValueException(sprintf('DB_DRIVER must be sqlite, mysql or pgsql, not %s.', var_export($driver, true))),
        };
    }

    /**
     * Create the users table.
     *
     * @return void
     */
    private function createUsersTable(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index('name');
            $table->index('organization_id');
            $table->index('created_at');
            $table->index('updated_at');
            $table->index(['status', 'name']);
        });
    }

    /**
     * Create the organizations table.
     *
     * @return void
     */
    private function createOrganizationsTable(): void
    {
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });
    }

    /**
     * Create the posts table.
     *
     * @return void
     */
    private function createPostsTable(): void
    {
        Schema::dropIfExists('posts');
        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title');
            $table->text('body');
            $table->boolean('published')->default(false);
            $table->timestamps();

            $table->index('user_id');
            $table->index(['user_id', 'published']);
        });
    }

    /**
     * Create the profiles table.
     *
     * @return void
     */
    private function createProfilesTable(): void
    {
        Schema::dropIfExists('profiles');
        Schema::create('profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('bio')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Create the tags table.
     *
     * @return void
     */
    private function createTagsTable(): void
    {
        Schema::dropIfExists('tags');
        Schema::create('tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });
    }

    /**
     * Create the post_tag pivot table.
     *
     * @return void
     */
    private function createPostTagTable(): void
    {
        Schema::dropIfExists('post_tag');
        Schema::create('post_tag', function (Blueprint $table): void {
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('tag_id');
            $table->string('role')->nullable();
            $table->timestamp('tagged_at')->nullable();
            $table->primary(['post_id', 'tag_id']);
        });
    }

    /**
     * Create the countries table with a non-incrementing string primary key.
     *
     * @return void
     */
    private function createCountriesTable(): void
    {
        Schema::dropIfExists('countries');
        Schema::create('countries', function (Blueprint $table): void {
            $table->string('code')->primary();
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Create the country_post pivot table keyed by the country code.
     *
     * @return void
     */
    private function createCountryPostTable(): void
    {
        Schema::dropIfExists('country_post');
        Schema::create('country_post', function (Blueprint $table): void {
            $table->unsignedBigInteger('post_id');
            $table->string('country_code');
            $table->primary(['post_id', 'country_code']);
        });
    }

    /**
     * Create the logs table.
     *
     * @return void
     */
    private function createLogsTable(): void
    {
        Schema::dropIfExists('logs');
        Schema::create('logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('level');
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('created_at', 6)->nullable();

            $table->index(['level', 'created_at']);
        });
    }

    /**
     * Create the soft-deleting articles table.
     *
     * @return void
     */
    private function createArticlesTable(): void
    {
        Schema::dropIfExists('articles');
        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title');
            $table->string('slug')->unique();
            $table->text('body');
            $table->text('summary');
            $table->string('status')->default('draft');
            $table->unsignedInteger('views')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('user_id');
            $table->index('views');
            $table->index(['status', 'views']);
        });
    }

    /**
     * Create the article_tag pivot table.
     *
     * @return void
     */
    private function createArticleTagTable(): void
    {
        Schema::dropIfExists('article_tag');
        Schema::create('article_tag', function (Blueprint $table): void {
            $table->unsignedBigInteger('article_id');
            $table->unsignedBigInteger('tag_id');
            $table->primary(['article_id', 'tag_id']);
        });
    }

    /**
     * Create the soft-deleting comments table.
     *
     * @return void
     */
    private function createCommentsTable(): void
    {
        Schema::dropIfExists('comments');
        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('body');
            $table->timestamps();
            $table->softDeletes();

            $table->index('user_id');
        });
    }

    /**
     * Create the devices table, holding a pure enum platform and a backed enum
     * status.
     *
     * @return void
     */
    private function createDevicesTable(): void
    {
        Schema::dropIfExists('devices');
        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->string('platform')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    /**
     * Create the import rows table, with no primary key and no index.
     *
     * @return void
     */
    private function createImportRowsTable(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::create('import_rows', function (Blueprint $table): void {
            $table->string('reference');
            $table->string('payload');
        });
    }

    /**
     * Create the notes table, attached to any model and tagged through
     * labelables.
     *
     * @return void
     */
    private function createNotesTable(): void
    {
        Schema::dropIfExists('notes');
        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->nullableMorphs('noteable');
            $table->unsignedBigInteger('primary_contact_id')->nullable();
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->string('kind')->nullable();
            $table->integer('priority')->nullable();
            $table->boolean('pinned')->nullable();
            $table->string('status')->nullable();
            $table->text('meta')->nullable();
            $table->json('options')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Create the labelables pivot table, tagging any model.
     *
     * @return void
     */
    private function createLabelablesTable(): void
    {
        Schema::dropIfExists('labelables');
        Schema::create('labelables', function (Blueprint $table): void {
            $table->unsignedBigInteger('tag_id');
            $table->morphs('labelable');
        });
    }

    /**
     * Create the typed widgets table, holding one column per column type and
     * cast, the common ones with a nullable twin.
     *
     * @return void
     */
    private function createTypedWidgetsTable(): void
    {
        Schema::dropIfExists('typed_widgets');
        Schema::create('typed_widgets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();

            foreach (['' => false, 'nullable_' => true] as $prefix => $nullable) {
                $columns = [
                    $table->decimal($prefix . 'price', 10, 2),
                    $table->decimal($prefix . 'weight', 10, 2),
                    $table->date($prefix . 'released_on'),
                    $table->dateTime($prefix . 'seen_at'),
                    $table->time($prefix . 'opens_at'),
                    $table->boolean($prefix . 'active'),
                    $table->boolean($prefix . 'flagged'),
                    $table->json($prefix . 'settings'),
                    $table->json($prefix . 'aliases'),
                    $table->json($prefix . 'metadata'),
                    $table->uuid($prefix . 'reference'),
                    $table->string($prefix . 'status'),
                ];

                foreach ($columns as $column) {
                    $column->nullable($nullable);
                }
            }

            $table->bigInteger('type_big_integer');
            $table->integer('type_integer');
            $table->mediumInteger('type_medium_integer');
            $table->smallInteger('type_small_integer');
            $table->tinyInteger('type_tiny_integer');
            $table->float('type_float');
            $table->float('type_real', 24);
            $table->double('type_double');
            $table->char('type_char', 3);
            $table->string('type_string');
            $table->tinyText('type_tiny_text');
            $table->text('type_text');
            $table->mediumText('type_medium_text');
            $table->longText('type_long_text');
            $table->enum('type_enum', ['small', 'large']);
            $table->json('type_json');
            $table->jsonb('type_jsonb');
            $table->ulid('type_ulid');
            $table->date('type_date');
            $table->dateTimeTz('type_date_time_tz');
            $table->timeTz('type_time_tz');
            $table->timestamp('type_timestamp');
            $table->timestampTz('type_timestamp_tz');
            $table->binary('type_binary')->nullable();

            $table->string('cast_integer');
            $table->decimal('cast_float', 8, 2);
            $table->integer('cast_string');
            $table->dateTime('cast_timestamp');
            $table->dateTime('cast_datetime');
            $table->date('cast_immutable_date');
            $table->date('cast_formatted_date');
            $table->dateTime('cast_formatted_immutable_datetime');
            $table->text('cast_encrypted');
            $table->string('cast_hashed');
            $table->string('cast_stringable');
            $table->string('cast_uri');
            $table->json('cast_json');
            $table->json('cast_object');
            $table->text('cast_encrypted_object');
            $table->json('cast_array_object');
            $table->string('cast_custom');

            $table->json('statuses');
            $table->json('nullable_statuses')->nullable();
            $table->json('undeclared_statuses');
            $table->json('levels');
            $table->json('platforms');

            $table->string('declared_status');
            $table->string('nullable_declared_status')->nullable();

            $table->timestamps();

            $table->index('user_id');
        });
    }

    /**
     * Create the events table, stamped with a NOT NULL indexed microsecond
     * timestamp.
     *
     * @return void
     */
    private function createEventsTable(): void
    {
        Schema::dropIfExists('events');
        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamp('occurred_at', 6);

            $table->index('occurred_at');
        });
    }

    /**
     * Create the releases table, holding a NOT NULL indexed pure enum platform.
     *
     * @return void
     */
    private function createReleasesTable(): void
    {
        Schema::dropIfExists('releases');
        Schema::create('releases', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('platform');
            $table->timestamps();

            $table->index('platform');
        });
    }

    /**
     * Create the projects table, whose owner is a foreign key to users.
     *
     * @return void
     */
    private function createProjectsTable(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Create the project_tag pivot table, both of whose keys are foreign keys.
     *
     * @return void
     */
    private function createProjectTagTable(): void
    {
        Schema::create('project_tag', function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained();
            $table->primary(['project_id', 'tag_id']);
        });
    }

    /**
     * Create the soft-deleting gatherings table, whose sessions are gatherings
     * under a parent.
     *
     * @return void
     */
    private function createGatheringsTable(): void
    {
        Schema::dropIfExists('gatherings');
        Schema::create('gatherings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->string('visibility')->default('public');
            $table->timestamp('starts_at');
            $table->double('latitude');
            $table->double('longitude');
            $table->softDeletes();

            $table->index('parent_id');
            $table->index('user_id');
            $table->index('starts_at');
        });
    }

    /**
     * Drop the foreign-key constrained tables, children first, so the tables
     * they reference can be rebuilt.
     *
     * @return void
     */
    private function dropForeignKeyTables(): void
    {
        Schema::dropIfExists('project_tag');
        Schema::dropIfExists('projects');
    }

    /**
     * Create the indexes the shipped search drivers prove declarations against.
     *
     * MySQL takes one fulltext index over both columns, PostgreSQL one trigram
     * index each, and SQLite none.
     *
     * @return void
     */
    private function createSearchIndexes(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {

            DB::statement('alter table `users` add fulltext index `users_search_ngram` (`name`, `email`) with parser ngram');

            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        DB::statement('create extension if not exists pg_trgm');
        DB::statement('create index users_name_trgm on users using gin (name gin_trgm_ops)');
        DB::statement('create index users_email_trgm on users using gin (email gin_trgm_ops)');
    }
}
