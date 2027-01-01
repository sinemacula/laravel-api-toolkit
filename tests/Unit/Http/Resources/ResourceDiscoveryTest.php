<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Attributes\ForModel;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery;
use Tests\Concerns\AssertsRefusedSettings;
use Tests\Fixtures\Discovery\Additional\MemberResource;
use Tests\Fixtures\Discovery\Additional\MemberSummaryResource;
use Tests\Fixtures\Discovery\AdditionalInvalid\MissingModelSummaryResource;
use Tests\Fixtures\Discovery\Conflict\FirstUserResource;
use Tests\Fixtures\Discovery\Conflict\SecondUserResource;
use Tests\Fixtures\Discovery\Invalid\MissingModelResource;
use Tests\Fixtures\Discovery\Multi\MultiModelResource;
use Tests\Fixtures\Discovery\Partial\PartlyBoundResource;
use Tests\Fixtures\Discovery\Primary\ChildDiscoveredUserResource;
use Tests\Fixtures\Discovery\Primary\DiscoveredUserResource;
use Tests\Fixtures\Discovery\Primary\Nested\DiscoveredPostResource;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\Fixtures\Support\DirectoryOpenRecorder;
use Tests\Fixtures\Support\FunctionOverrides;
use Tests\TestCase;

/**
 * Tests for the attribute-based resource discovery.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceDiscovery::class)]
#[CoversClass(ForModel::class)]
final class ResourceDiscoveryTest extends TestCase
{
    use AssertsRefusedSettings;

    /**
     * Test that attributed resources are discovered recursively in sorted-file
     * order, ignoring classes without the attribute.
     *
     * @return void
     */
    public function testDiscoversAttributedResourcesRecursively(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that a non-resource class, an abstract resource or a resource with a
     * missing model is skipped with a warning.
     *
     * @return void
     */
    public function testInvalidBindingsAreSkippedWithAWarning(): void
    {
        Log::shouldReceive('warning')->times(3);

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Invalid')]);

        self::assertSame([], $this->discovery()->discover());
    }

    /**
     * Test that when two resources claim the same model the first discovered
     * binding wins and the conflict is logged.
     *
     * @return void
     */
    public function testConflictKeepsFirstDiscoveredBindingAndWarns(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'multiple resources')
                && str_contains($message, 'ignoring [Tests\Fixtures\Discovery\Conflict\SecondUserResource]. Declare the canonical resource'));

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Conflict')]);

        self::assertSame([
            User::class => FirstUserResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that a model conflict fails hard when schema validation is enabled.
     *
     * @return void
     */
    public function testConflictFailsHardUnderSchemaValidation(): void
    {
        Config::set('api-toolkit.resources.validate_schemas', true);
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Conflict')]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/ignoring \[Tests\\\Fixtures\\\Discovery\\\Conflict\\\SecondUserResource\]\. Declare the canonical resource/');

        $this->discovery()->discover();
    }

    /**
     * Test that overlapping configured paths do not duplicate a binding or
     * produce a spurious conflict.
     *
     * @return void
     */
    public function testOverlappingPathsAreDeduplicated(): void
    {
        Log::shouldReceive('warning')->never();

        Config::set('api-toolkit.resources.paths', [
            $this->fixturePath('Primary'),
            $this->fixturePath('Primary/Nested'),
        ]);

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that files are visited in sorted order across paths, so the
     * first-discovered binding wins regardless of path order.
     *
     * The Conflict directory sorts before Primary, so its resource wins
     * although Primary is configured first.
     *
     * @return void
     */
    public function testFilesAreVisitedInSortedOrderAcrossPaths(): void
    {
        Log::shouldReceive('warning')->times(2);

        Config::set('api-toolkit.resources.paths', [
            $this->fixturePath('Primary'),
            $this->fixturePath('Conflict'),
        ]);

        self::assertSame([
            User::class => FirstUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that a configured path that does not exist is skipped without an
     * attempt to open it, which would throw even when the throw is caught.
     *
     * @return void
     */
    public function testMissingPathIsSkippedWithoutOpeningIt(): void
    {
        DirectoryOpenRecorder::register();

        try {
            Config::set('api-toolkit.resources.paths', [DirectoryOpenRecorder::SCHEME . '://missing']);

            self::assertSame([], $this->discovery()->discover());
            self::assertSame([], DirectoryOpenRecorder::$opened);
        } finally {
            DirectoryOpenRecorder::unregister();
        }
    }

    /**
     * Test that a subdirectory the scan cannot read is skipped while its
     * siblings are still scanned.
     *
     * @return void
     */
    public function testUnreadableSubdirectoryIsSkipped(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);
        $locked    = $directory . '/Locked';

        mkdir($locked, 0o755, true);
        copy($this->fixturePath('Primary') . '/DiscoveredUserResource.php', $directory . '/DiscoveredUserResource.php');
        chmod($locked, 0o000);
        clearstatcache();

        try {
            if (is_readable($locked)) {
                self::markTestSkipped('The subdirectory stayed readable, so the iterator failure cannot be provoked.');
            }

            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => DiscoveredUserResource::class,
            ], $this->discovery()->discover());
        } finally {
            chmod($locked, 0o755);
            rmdir($locked);
            unlink($directory . '/DiscoveredUserResource.php');
            rmdir($directory);
        }
    }

    /**
     * Test that a scan root the iterator cannot open yields no bindings instead
     * of propagating the failure.
     *
     * @return void
     */
    public function testUnreadableScanRootYieldsNoBindings(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $contents = file_get_contents($this->fixturePath('Primary') . '/DiscoveredUserResource.php');

        assert($contents !== false);

        $file = $directory . '/DiscoveredUserResource.php';

        file_put_contents($file, $contents);
        chmod($directory, 0o000);
        clearstatcache();

        try {
            if (is_readable($directory)) {
                self::markTestSkipped('The scan root stayed readable, so the iterator failure cannot be provoked.');
            }

            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([], $this->discovery()->discover());
        } finally {
            chmod($directory, 0o755);
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * Test that null paths scan the application's resource directory.
     *
     * The app path is redirected to an isolated temporary tree so the test is
     * deterministic under parallel runs.
     *
     * @return void
     */
    public function testNullPathsScanTheDefaultDirectory(): void
    {
        assert($this->app !== null);

        Config::set('api-toolkit.resources.paths', null);

        $base = sys_get_temp_dir() . '/resource-discovery-default-' . uniqid((string) getmypid(), true);

        mkdir($base . '/Http/Resources', 0o755, true);

        $this->app->useAppPath($base);

        $contents = file_get_contents($this->fixturePath('Primary') . '/DiscoveredUserResource.php');

        assert($contents !== false);

        $file = $base . '/Http/Resources/DiscoveredUserResource.php';

        file_put_contents($file, $contents);

        try {
            self::assertSame([User::class => DiscoveredUserResource::class], $this->discovery()->scan()['bindings']);
        } finally {
            unlink($file);
            rmdir($base . '/Http/Resources');
            rmdir($base . '/Http');
            rmdir($base);
        }
    }

    /**
     * Provide malformed paths settings, with the message each fails with.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedPathsProvider(): iterable
    {
        yield 'false' => [false, 'The api-toolkit.resources.paths setting must be a list of non-empty strings, or null; [false] given.'];
        yield 'a single path' => ['not-an-array', 'The api-toolkit.resources.paths setting must be a list of non-empty strings, or null; [\'not-an-array\'] given.'];
        yield 'a non-string entry' => [[123], 'The api-toolkit.resources.paths.0 setting must be a non-empty string; [123] given.'];
    }

    /**
     * Test that a malformed paths setting fails rather than disabling
     * discovery.
     *
     * @param  mixed  $paths
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedPathsProvider')]
    public function testMalformedPathsConfigurationFails(mixed $paths, string $message): void
    {
        Config::set('api-toolkit.resources.paths', $paths);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->discovery()->scan();
    }

    /**
     * Provide resource maps that are not an array.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedResourceMapProvider(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'a string' => ['not-an-array', '\'not-an-array\''];
    }

    /**
     * Test that a malformed resource map fails the merge rather than being
     * replaced by the discovered bindings.
     *
     * @param  mixed  $map
     * @param  string  $given
     * @return void
     */
    #[DataProvider('malformedResourceMapProvider')]
    public function testMergeRefusesAMalformedResourceMap(mixed $map, string $given): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);
        Config::set('api-toolkit.resources.resource_map', $map);

        $this->assertRefused(fn () => $this->discovery()->merge(), sprintf('The api-toolkit.resources.resource_map setting must be an array; [%s] given.', $given));

        self::assertSame($map, Config::get('api-toolkit.resources.resource_map'));
        self::assertNull(Config::get('api-toolkit.resources.discovered_bindings'));
    }

    /**
     * Test that a compiled map is served without scanning, so the invalid
     * bindings on the configured paths raise no warning.
     *
     * @return void
     */
    public function testCompiledMapIsServedWithoutScanning(): void
    {
        Log::shouldReceive('warning')->never();

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Invalid')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledMap([User::class => FirstUserResource::class]);

        self::assertSame([User::class => FirstUserResource::class], $this->discovery()->discover());

        $this->discovery()->merge();

        self::assertSame([FirstUserResource::class], Config::get(ResourceDiscovery::RESOURCES_KEY));
    }

    /**
     * Test that an empty compiled map is honoured rather than treated as
     * absent, so a build that discovered nothing never scans on boot.
     *
     * @return void
     */
    public function testEmptyCompiledMapIsHonoured(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledMap([]);

        self::assertSame([], $this->discovery()->discover());
    }

    /**
     * Test that discovery scans the configured paths when no compiled map
     * exists, detecting the absence without raising a warning.
     *
     * @return void
     */
    public function testMissingCompiledMapFallsBackToScanning(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();

        set_error_handler(static function (int $level, string $message): never {
            throw new \LogicException($message);
        });

        try {
            self::assertSame([
                User::class => DiscoveredUserResource::class,
                Post::class => DiscoveredPostResource::class,
            ], $this->discovery()->discover());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Test that a compiled file that does not return an array is ignored in
     * favour of a scan.
     *
     * @return void
     */
    public function testCompiledFileWithoutAnArrayFallsBackToScanning(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledResources("<?php return 'stale';\n");

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Provide compiled files that do not hold both lists of the catalogue.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompleteCatalogueProvider(): iterable
    {
        yield 'a bare map' => [[User::class => FirstUserResource::class]];
        yield 'bindings without resources' => [['bindings' => [User::class => FirstUserResource::class]]];
        yield 'resources without bindings' => [['resources' => [FirstUserResource::class]]];
        yield 'resources that are not a list' => [['bindings' => [], 'resources' => FirstUserResource::class, 'additional' => []]];
        yield 'no additional resources list' => [['bindings' => [User::class => FirstUserResource::class], 'resources' => [FirstUserResource::class]]];
    }

    /**
     * Test that a compiled file without both lists is ignored in favour of a
     * scan.
     *
     * @param  array<string, mixed>  $compiled
     * @return void
     */
    #[DataProvider('incompleteCatalogueProvider')]
    public function testIncompleteCompiledCatalogueFallsBackToScanning(array $compiled): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledResources('<?php return ' . var_export($compiled, true) . ';');

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that every instantiable resource under the paths is discovered,
     * bound to a model or not.
     *
     * @return void
     */
    public function testResourcesListsEveryResourceUnderThePaths(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary'), $this->fixturePath('Invalid')]);

        self::assertSame([
            MissingModelResource::class,
            ChildDiscoveredUserResource::class,
            DiscoveredUserResource::class,
            DiscoveredPostResource::class,
        ], $this->discovery()->scan()['resources']);
    }

    /**
     * Test that a compiled map removed after its existence check, as by a
     * racing optimize:clear, falls back to a scan.
     *
     * @return void
     */
    public function testCompiledMapClearedMidBootFallsBackToScanning(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();

        FunctionOverrides::set('is_file', static fn (): bool => true);

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that the compiled map lives in the application's bootstrap cache
     * directory.
     *
     * @return void
     */
    public function testCachePathIsUnderTheBootstrapCacheDirectory(): void
    {
        assert($this->app !== null);

        $this->useIsolatedBootstrapPath();

        self::assertSame($this->app->bootstrapPath('cache/api-toolkit-resources.php'), $this->discovery()->cachePath());
    }

    /**
     * Test that an explicit scan ignores the compiled map, so rebuilding it
     * never re-writes a stale map.
     *
     * @return void
     */
    public function testScanIgnoresTheCompiledMap(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledMap([User::class => FirstUserResource::class]);

        self::assertSame([
            'bindings' => [
                User::class => DiscoveredUserResource::class,
                Post::class => DiscoveredPostResource::class,
            ],
            'resources' => [
                ChildDiscoveredUserResource::class,
                DiscoveredUserResource::class,
                DiscoveredPostResource::class,
            ],
            'additional' => [],
        ], $this->discovery()->scan());
    }

    /**
     * Test that a repeated ForModel attribute binds one resource to several
     * models.
     *
     * @return void
     */
    public function testRepeatedAttributeBindsMultipleModels(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Multi')]);

        self::assertSame([
            User::class => MultiModelResource::class,
            Post::class => MultiModelResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that a binding refused for a missing model, or for a model already
     * bound, leaves the class's later bindings in place.
     *
     * @return void
     */
    public function testRefusedBindingKeepsTheClassesLaterBindings(): void
    {
        Log::shouldReceive('warning')->twice();

        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $file = $directory . '/claims.php';

        file_put_contents($file, implode("\n", [
            '<?php',
            'namespace Tests\Fixtures\Discovery\Conflict;',
            'class FirstUserResource {}',
            'namespace Tests\Fixtures\Discovery\Multi;',
            'class MultiModelResource {}',
        ]));

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => FirstUserResource::class,
                Post::class => MultiModelResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($file);
            rmdir($directory);
        }

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Partial')]);

        self::assertSame([Post::class => PartlyBoundResource::class], $this->discovery()->discover());
    }

    /**
     * Test that no model conflict is reported, and schema validation passes,
     * when the model is declared explicitly in the resource map.
     *
     * @return void
     */
    public function testConflictIsSuppressedWhenModelDeclaredExplicitly(): void
    {
        Log::shouldReceive('warning')->never();

        Config::set('api-toolkit.resources.validate_schemas', true);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Conflict')]);

        self::assertSame([
            User::class => FirstUserResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that two scanned files declaring the same class produce a single
     * binding silently - a duplicate file is not an ambiguity.
     *
     * @return void
     */
    public function testDuplicateDeclarationsOfTheSameClassAreSkippedSilently(): void
    {
        Log::shouldReceive('warning')->never();

        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $contents = file_get_contents($this->fixturePath('Conflict') . '/FirstUserResource.php');

        assert($contents !== false);

        file_put_contents($directory . '/CopyOne.php', $contents);
        file_put_contents($directory . '/CopyTwo.php', $contents);

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => FirstUserResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($directory . '/CopyOne.php');
            unlink($directory . '/CopyTwo.php');
            rmdir($directory);
        }
    }

    /**
     * Test that enabling schema validation ignores the compiled map, so every
     * diagnostic runs on every boot.
     *
     * @return void
     */
    public function testSchemaValidationIgnoresTheCompiledMap(): void
    {
        Config::set('api-toolkit.resources.validate_schemas', true);
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);

        $this->useIsolatedBootstrapPath();
        $this->writeCompiledMap([User::class => FirstUserResource::class]);

        self::assertSame([
            User::class => DiscoveredUserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], $this->discovery()->discover());
    }

    /**
     * Test that a published config predating the paths key fails rather than
     * scanning the default directory.
     *
     * @return void
     */
    public function testMissingPathsKeyFails(): void
    {
        $resources = Config::get('api-toolkit.resources');

        assert(is_array($resources));

        unset($resources['paths']);

        Config::set('api-toolkit.resources', $resources);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The api-toolkit.resources.paths setting is missing; add it from the published config.');

        $this->discovery()->scan();
    }

    /**
     * Test that the null default scans the application resource directory and
     * each module's app_path('{Module}/Http/Resources').
     *
     * The app path is redirected to an isolated temporary tree so the test is
     * deterministic under parallel runs.
     *
     * @return void
     */
    public function testNullDefaultDiscoversApplicationAndModuleResources(): void
    {
        assert($this->app !== null);

        $base = sys_get_temp_dir() . '/resource-discovery-app-' . uniqid((string) getmypid(), true);

        mkdir($base . '/Http/Resources', 0o755, true);
        mkdir($base . '/Blog/Http/Resources', 0o755, true);

        $contents = file_get_contents($this->fixturePath('Primary') . '/DiscoveredUserResource.php');

        assert($contents !== false);

        file_put_contents($base . '/Blog/Http/Resources/DiscoveredUserResource.php', $contents);

        $this->app->useAppPath($base);

        $resources = Config::get('api-toolkit.resources');

        assert(is_array($resources));

        $resources['paths'] = null;

        Config::set('api-toolkit.resources', $resources);

        try {
            self::assertSame([
                User::class => DiscoveredUserResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($base . '/Blog/Http/Resources/DiscoveredUserResource.php');
            rmdir($base . '/Blog/Http/Resources');
            rmdir($base . '/Blog/Http');
            rmdir($base . '/Blog');
            rmdir($base . '/Http/Resources');
            rmdir($base . '/Http');
            rmdir($base);
        }
    }

    /**
     * Test that a file removed between enumeration and read yields no classes
     * instead of aborting discovery.
     *
     * @return void
     */
    public function testVanishedFileYieldsNoClasses(): void
    {
        $method = new \ReflectionMethod(ResourceDiscovery::class, 'classesFromFile');

        $result = $method->invoke($this->discovery(), $this->fixturePath('Primary') . '/DoesNotExist.php');

        self::assertSame([], $result);
    }

    /**
     * Test that a vanished file yields no classes when read warnings are not
     * reported.
     *
     * @return void
     */
    public function testVanishedFileYieldsNoClassesWithWarningsUnreported(): void
    {
        $method = new \ReflectionMethod(ResourceDiscovery::class, 'classesFromFile');

        $reporting = error_reporting(E_ALL & ~E_WARNING);

        try {
            $result = $method->invoke($this->discovery(), $this->fixturePath('Primary') . '/DoesNotExist.php');
        } finally {
            error_reporting($reporting);
        }

        self::assertSame([], $result);
    }

    /**
     * Test that both attributed resources in a multi-class, multi-namespace
     * file bind and a trailing unloadable class is skipped.
     *
     * @return void
     */
    public function testEveryClassInAMultiClassFileIsDiscovered(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $file = $directory . '/multi-class.php';

        file_put_contents($file, implode("\n", [
            '<?php',
            'namespace Tests\Fixtures\Discovery\Primary;',
            'class ZzUnloadableHelper {}',
            'class PlainHelper {}',
            'class DiscoveredUserResource {}',
            'namespace Tests\Fixtures\Discovery\Primary\Nested;',
            'class DiscoveredPostResource {}',
            'namespace Ghost\Discovery;',
            'class ZzTrailingGhost {}',
        ]));

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => DiscoveredUserResource::class,
                Post::class => DiscoveredPostResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * Test that a scanned file declaring no class, or declaring a class the
     * autoloader cannot locate, is skipped without side effects.
     *
     * @return void
     */
    public function testFilesWithoutALoadableClassAreSkipped(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $files = [
            'functions.php'          => "<?php\n\nfunction resourceDiscoveryFixtureNoop(): void {}\n",
            'ghost.php'              => "<?php\n\nnamespace Ghost\\Discovery;\n\nclass Ghost {}\n",
            'global-class.php'       => "<?php\n\nclass ResourceDiscoveryGlobalFixture {}\n",
            'dangling-class.php'     => '<?php class',
            'trailing-namespace.php' => '<?php namespace ',
            'braced-namespace.php'   => "<?php\n\nnamespace Ghost\\Braced {\n    class BracedGhost {}\n}\n",
            'enum.php'               => "<?php\n\nnamespace Ghost\\Discovery;\n\nenum GhostShape {}\n",
            'trait.php'              => "<?php\n\nnamespace Ghost\\Discovery;\n\ntrait GhostConcern {}\n",
            'notes.txt'              => 'not a php file',
        ];

        foreach ($files as $name => $contents) {
            file_put_contents($directory . '/' . $name, $contents);
        }

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([], $this->discovery()->discover());
        } finally {
            foreach (array_keys($files) as $name) {
                unlink($directory . '/' . $name);
            }

            rmdir($directory);
        }
    }

    /**
     * Test that a stray non-PHP file in a resource directory does not halt
     * enumeration.
     *
     * @return void
     */
    public function testNonPhpFilesDoNotHaltDiscovery(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $contents = file_get_contents($this->fixturePath('Primary') . '/DiscoveredUserResource.php');

        assert($contents !== false);

        file_put_contents($directory . '/notes.txt', 'not a php file');
        file_put_contents($directory . '/DiscoveredUserResource.php', $contents);

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => DiscoveredUserResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($directory . '/notes.txt');
            unlink($directory . '/DiscoveredUserResource.php');
            rmdir($directory);
        }
    }

    /**
     * Test that a dangling symlink beside a resource does not halt discovery.
     *
     * @return void
     */
    public function testDanglingSymlinkDoesNotHaltDiscovery(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        copy($this->fixturePath('Primary') . '/DiscoveredUserResource.php', $directory . '/DiscoveredUserResource.php');
        symlink($directory . '/Removed.php', $directory . '/Dangling.php');

        try {
            Config::set('api-toolkit.resources.paths', [$directory]);

            self::assertSame([
                User::class => DiscoveredUserResource::class,
            ], $this->discovery()->discover());
        } finally {
            unlink($directory . '/Dangling.php');
            unlink($directory . '/DiscoveredUserResource.php');
            rmdir($directory);
        }
    }

    /**
     * Test that a class in the global namespace resolves without a leading
     * namespace separator.
     *
     * @return void
     */
    public function testGlobalNamespaceClassNameHasNoLeadingSeparator(): void
    {
        $directory = sys_get_temp_dir() . '/resource-discovery-' . uniqid((string) getmypid(), true);

        mkdir($directory, 0o755, true);

        $file = $directory . '/global-class.php';

        file_put_contents($file, "<?php\n\nclass ResourceDiscoveryGlobalProbe {}\n");

        $method = new \ReflectionMethod(ResourceDiscovery::class, 'classesFromFile');

        try {
            self::assertSame(['ResourceDiscoveryGlobalProbe'], $method->invoke($this->discovery(), $file));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * Test that the namespace name is read only from the token abutting the
     * keyword.
     *
     * @return void
     */
    public function testNamespaceNameIsReadFromTheTokenAbuttingTheKeyword(): void
    {
        $tokens = \PhpToken::tokenize('<?php namespace(Foo)');
        $method = new \ReflectionMethod(ResourceDiscovery::class, 'namespaceFromTokens');

        // The token at index 2 is not a name, so index 3 must never be read
        self::assertNull($method->invoke($this->discovery(), $tokens, 1));
    }

    /**
     * Test that the declared class name is read only from the token abutting
     * the keyword.
     *
     * @return void
     */
    public function testDeclaredNameIsReadFromTheTokenAbuttingTheKeyword(): void
    {
        $tokens = \PhpToken::tokenize('<?php class(Foo)');
        $method = new \ReflectionMethod(ResourceDiscovery::class, 'declaredNameFromTokens');

        // The token at index 2 is not a name, so index 3 must never be read
        self::assertNull($method->invoke($this->discovery(), $tokens, 1, null));
    }

    /**
     * Test that a class keyword preceded by a double colon is a class-constant
     * reference, never a declaration.
     *
     * @return void
     */
    public function testClassConstantReferenceIsNeverADeclaration(): void
    {
        $tokens = \PhpToken::tokenize('<?php Foo::class Bar');
        $method = new \ReflectionMethod(ResourceDiscovery::class, 'declaredNameFromTokens');

        // The double colon at index 2 must short-circuit before index 5 is read
        self::assertNull($method->invoke($this->discovery(), $tokens, 3, $tokens[2]));
    }

    /**
     * Test that the merge places the discovered bindings beneath the explicit
     * map and records the bindings it contributed.
     *
     * @return void
     */
    public function testMergePlacesDiscoveredBindingsBeneathTheExplicitMap(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);

        $this->discovery()->merge();

        self::assertSame([
            User::class => UserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], Config::get('api-toolkit.resources.resource_map'));

        self::assertSame([
            Post::class => DiscoveredPostResource::class,
        ], Config::get('api-toolkit.resources.discovered_bindings'));

        self::assertSame([
            ChildDiscoveredUserResource::class,
            DiscoveredUserResource::class,
            DiscoveredPostResource::class,
        ], Config::get(ResourceDiscovery::RESOURCES_KEY));
    }

    /**
     * Test that the merge records the discovered resources when none of them
     * binds a model, leaving out a resource with no type.
     *
     * @return void
     */
    public function testMergeRecordsResourcesWithoutBindings(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Invalid')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);

        $this->discovery()->merge();

        self::assertSame([User::class => UserResource::class], Config::get('api-toolkit.resources.resource_map'));
        self::assertSame([MissingModelResource::class], Config::get(ResourceDiscovery::RESOURCES_KEY));
    }

    /**
     * Test that the merge replaces the bindings an earlier merge contributed,
     * as a config cached after a merge holds, while explicit entries stay.
     *
     * @return void
     */
    public function testMergeReplacesBindingsAnEarlierMergeContributed(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);
        Config::set('api-toolkit.resources.resource_map', [
            User::class => FirstUserResource::class,
            Post::class => PostResource::class,
        ]);
        Config::set('api-toolkit.resources.discovered_bindings', [User::class => FirstUserResource::class]);

        $this->discovery()->merge();

        self::assertSame([
            Post::class => PostResource::class,
            User::class => DiscoveredUserResource::class,
        ], Config::get('api-toolkit.resources.resource_map'));

        self::assertSame([
            User::class => DiscoveredUserResource::class,
        ], Config::get('api-toolkit.resources.discovered_bindings'));
    }

    /**
     * Test that the merge drops the bindings an earlier merge contributed when
     * nothing is discovered any more.
     *
     * @return void
     */
    public function testMergeDropsEarlierContributionsWhenNothingIsDiscovered(): void
    {
        Config::set('api-toolkit.resources.paths', []);
        Config::set('api-toolkit.resources.resource_map', [
            User::class => FirstUserResource::class,
            Post::class => PostResource::class,
        ]);
        Config::set('api-toolkit.resources.discovered_bindings', [User::class => FirstUserResource::class]);

        $this->discovery()->merge();

        self::assertSame([Post::class => PostResource::class], Config::get('api-toolkit.resources.resource_map'));
        self::assertSame([], Config::get('api-toolkit.resources.discovered_bindings'));
    }

    /**
     * Test that the merge leaves the map untouched when nothing is discovered
     * and no earlier merge contributed, even for a malformed map, while the
     * resources an earlier merge recorded are cleared.
     *
     * @return void
     */
    public function testMergeWithNothingToMergeOnlyClearsTheRecordedResources(): void
    {
        Config::set('api-toolkit.resources.paths', []);
        Config::set('api-toolkit.resources.resource_map', 'not-an-array');
        Config::set(ResourceDiscovery::RESOURCES_KEY, [UserResource::class]);

        $this->discovery()->merge();

        self::assertSame('not-an-array', Config::get('api-toolkit.resources.resource_map'));
        self::assertNull(Config::get('api-toolkit.resources.discovered_bindings'));
        self::assertSame([], Config::get(ResourceDiscovery::RESOURCES_KEY));
    }

    /**
     * Test that an additional resource joins no conflict under schema
     * validation, and the merge records its model apart from the map.
     *
     * @return void
     */
    public function testAdditionalResourceIsRecordedBesideTheCanonicalOne(): void
    {
        Config::set('api-toolkit.resources.validate_schemas', true);
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Additional')]);
        Config::set('api-toolkit.resources.resource_map', []);

        $this->discovery()->merge();

        self::assertSame([User::class => MemberResource::class], Config::get('api-toolkit.resources.resource_map'));
        self::assertSame([MemberResource::class, MemberSummaryResource::class], Config::get(ResourceDiscovery::RESOURCES_KEY));
        self::assertSame([MemberSummaryResource::class => [User::class]], ResourceDiscovery::additional());
    }

    /**
     * Test that two canonical claims still conflict beside an additional one.
     *
     * @return void
     */
    public function testCanonicalClaimsStillConflictBesideAnAdditionalResource(): void
    {
        Config::set('api-toolkit.resources.validate_schemas', true);
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Additional'), $this->fixturePath('Conflict')]);

        $this->expectException(\LogicException::class);

        $this->discovery()->discover();
    }

    /**
     * Test that an additional resource of a missing model is skipped with a
     * warning.
     *
     * @return void
     */
    public function testAdditionalResourceOfAMissingModelIsSkipped(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, MissingModelSummaryResource::class) && str_contains($message, 'does not exist'));

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('AdditionalInvalid')]);

        self::assertSame([], $this->discovery()->scan()['additional']);
    }

    /**
     * Test that no additional resource is reported before a merge records any.
     *
     * @return void
     */
    public function testNoAdditionalResourceIsReportedBeforeAMerge(): void
    {
        Config::set(ResourceDiscovery::ADDITIONAL_KEY, null);

        self::assertSame([], ResourceDiscovery::additional());
    }

    /**
     * Test that malformed recorded bindings are treated as no contribution.
     *
     * @return void
     */
    public function testMalformedRecordedBindingsAreIgnored(): void
    {
        Config::set('api-toolkit.resources.paths', []);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);
        Config::set('api-toolkit.resources.discovered_bindings', 'not-an-array');

        $this->discovery()->merge();

        self::assertSame([User::class => UserResource::class], Config::get('api-toolkit.resources.resource_map'));
        self::assertSame('not-an-array', Config::get('api-toolkit.resources.discovered_bindings'));
    }

    /**
     * Test that a model bound only by an earlier merge is not treated as
     * explicitly declared, so a rebuild still reports a conflict on it.
     *
     * @return void
     */
    public function testConflictIsReportedForAModelBoundOnlyByAnEarlierMerge(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'ignoring [' . SecondUserResource::class . ']'));

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Conflict')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => FirstUserResource::class]);
        Config::set('api-toolkit.resources.discovered_bindings', [User::class => FirstUserResource::class]);

        self::assertSame([
            User::class => FirstUserResource::class,
        ], $this->discovery()->scan()['bindings']);
    }

    /**
     * Test that the merge keeps an explicit entry naming a different resource
     * from the one an earlier merge recorded for its model.
     *
     * @return void
     */
    public function testMergeKeepsAnExplicitEntryThatDiffersFromTheRecordedBinding(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);
        Config::set('api-toolkit.resources.discovered_bindings', [User::class => FirstUserResource::class]);

        $this->discovery()->merge();

        self::assertSame([
            User::class => UserResource::class,
            Post::class => DiscoveredPostResource::class,
        ], Config::get('api-toolkit.resources.resource_map'));

        self::assertSame([
            Post::class => DiscoveredPostResource::class,
        ], Config::get('api-toolkit.resources.discovered_bindings'));
    }

    /**
     * Test that an explicit entry naming a different resource from the one an
     * earlier merge recorded still resolves a conflict on its model.
     *
     * @return void
     */
    public function testConflictIsSuppressedByAnExplicitEntryThatDiffersFromTheRecordedBinding(): void
    {
        Log::shouldReceive('warning')->never();

        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Conflict')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);
        Config::set('api-toolkit.resources.discovered_bindings', [User::class => FirstUserResource::class]);

        self::assertSame([
            User::class => FirstUserResource::class,
        ], $this->discovery()->scan()['bindings']);
    }

    /**
     * Test that after a merge the explicit map holds the configured entries
     * without the bindings the merge contributed.
     *
     * @return void
     */
    public function testExplicitMapExcludesTheBindingsAMergeContributed(): void
    {
        Config::set('api-toolkit.resources.paths', [$this->fixturePath('Primary')]);
        Config::set('api-toolkit.resources.resource_map', [User::class => UserResource::class]);

        $this->discovery()->merge();

        self::assertSame([User::class => UserResource::class], $this->discovery()->explicitMap());
    }

    /**
     * Resolve the discovery service from the container.
     *
     * @return \SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery
     */
    private function discovery(): ResourceDiscovery
    {
        assert($this->app !== null);

        /** @var \SineMacula\ApiToolkit\Http\Resources\ResourceDiscovery */
        return $this->app->make(ResourceDiscovery::class);
    }

    /**
     * Resolve the absolute path to a discovery fixture directory.
     *
     * @param  string  $directory
     * @return string
     */
    private function fixturePath(string $directory): string
    {
        return dirname(__DIR__, 3) . '/Fixtures/Discovery/' . $directory;
    }
}
