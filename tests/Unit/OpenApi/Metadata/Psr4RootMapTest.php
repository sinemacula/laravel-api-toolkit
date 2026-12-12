<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Metadata;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Exceptions\MetadataReadException;
use SineMacula\ApiToolkit\OpenApi\Metadata\Psr4RootMap;
use Tests\TestCase;

/**
 * Tests for the Psr4RootMap.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Psr4RootMap::class)]
final class Psr4RootMapTest extends TestCase
{
    /**
     * Test that the raw prefix map is returned unchanged.
     *
     * @return void
     */
    public function testAllReturnsRawPrefixes(): void
    {
        $prefixes = ['App\\' => ['/app/src']];

        self::assertSame($prefixes, (new Psr4RootMap($prefixes))->all());
    }

    /**
     * Test that a Composer-built map exposes the package's own root.
     *
     * @return void
     */
    public function testFromComposerExposesNonVendorPrefixes(): void
    {
        self::assertContains('SineMacula\ApiToolkit', Psr4RootMap::fromComposer()->prefixes());
    }

    /**
     * Test that a composer.json yields its autoload roots, joined to its
     * directory, and not its autoload-dev roots.
     *
     * @return void
     */
    public function testFromComposerJsonReadsOnlyTheAutoloadRoots(): void
    {
        $file = $this->writeManifest(<<<'JSON'
            {
                "autoload": {"psr-4": {"App\\": "app/", "Domain\\": ["domain/", "shared/"]}},
                "autoload-dev": {"psr-4": {"Tests\\": "tests/"}}
            }
            JSON);

        $base = dirname($file);

        self::assertSame(
            ['App\\' => [$base . '/app/'], 'Domain\\' => [$base . '/domain/', $base . '/shared/']],
            Psr4RootMap::fromComposerJson($file)->all(),
        );
    }

    /**
     * Test that a composer.json keeps an absolute directory and a fallback
     * prefix, and reads backslashes as directory separators.
     *
     * @return void
     */
    public function testFromComposerJsonReadsDirectoriesAsComposerDoes(): void
    {
        $file = $this->writeManifest(<<<'JSON'
            {"autoload": {"psr-4": {"": "lib\\core/", "Acme\\": ["/opt/acme/src/", "C:\\acme\\src"]}}}
            JSON);

        self::assertSame(
            ['' => [dirname($file) . '/lib/core/'], 'Acme\\' => ['/opt/acme/src/', 'C:/acme/src']],
            Psr4RootMap::fromComposerJson($file)->all(),
        );
    }

    /**
     * Test that a composer.json without an autoload section maps nothing.
     *
     * @return void
     */
    public function testFromComposerJsonWithoutAutoloadIsEmpty(): void
    {
        self::assertSame([], Psr4RootMap::fromComposerJson($this->writeManifest('{"name": "acme/app"}'))->all());
    }

    /**
     * Test that a composer.json that does not exist is refused.
     *
     * @return void
     */
    public function testFromComposerJsonRefusesAMissingFile(): void
    {
        $file = sys_get_temp_dir() . '/api-toolkit-manifest-' . uniqid('', true) . '/composer.json';

        $this->expectException(MetadataReadException::class);
        $this->expectExceptionMessage('Unable to read the application composer.json at [' . $file . '].');

        Psr4RootMap::fromComposerJson($file);
    }

    /**
     * Test that a composer.json that is not valid JSON is refused.
     *
     * @return void
     */
    public function testFromComposerJsonRefusesInvalidJson(): void
    {
        $file = $this->writeManifest('{"autoload": ');

        $this->expectException(MetadataReadException::class);
        $this->expectExceptionMessage('The application composer.json at [' . $file . '] is not valid JSON: Syntax error');

        Psr4RootMap::fromComposerJson($file);
    }

    /**
     * Provide manifests whose autoload.psr-4 map is malformed.
     *
     * @return iterable<string, array{string}>
     */
    public static function malformedManifests(): iterable
    {
        yield 'manifest that is not an object' => ['null'];
        yield 'autoload that is not an object' => ['{"autoload": "app/"}'];
        yield 'psr-4 that is not an object' => ['{"autoload": {"psr-4": "app/"}}'];
        yield 'psr-4 that is a list' => ['{"autoload": {"psr-4": ["app/"]}}'];
        yield 'directory that is not a string' => ['{"autoload": {"psr-4": {"App": 1}}}'];
        yield 'directory list holding a non-string' => ['{"autoload": {"psr-4": {"App": ["app/", 1]}}}'];
    }

    /**
     * Test that a malformed autoload.psr-4 map is refused.
     *
     * @param  string  $json
     * @return void
     */
    #[DataProvider('malformedManifests')]
    public function testFromComposerJsonRefusesAMalformedPsr4Map(string $json): void
    {
        $file = $this->writeManifest($json);

        $this->expectException(MetadataReadException::class);
        $this->expectExceptionMessage('The application composer.json at [' . $file . '] must map each autoload.psr-4 namespace prefix to a directory or a list of directories.');

        Psr4RootMap::fromComposerJson($file);
    }

    /**
     * Test that the root package map holds its autoload root and none of its
     * autoload-dev roots.
     *
     * @return void
     */
    public function testFromRootPackageReadsTheRootComposerJson(): void
    {
        $root = (string) realpath(__DIR__ . '/../../../..');

        self::assertSame(['SineMacula\ApiToolkit\\' => [$root . '/src/']], Psr4RootMap::fromRootPackage()->all());
    }

    /**
     * Test that prefixes are trimmed, longest first, without vendor-only ones.
     *
     * @return void
     */
    public function testPrefixesAreLongestFirstAndExcludeVendorOnly(): void
    {
        $map = new Psr4RootMap([
            'App\\'        => ['/app/src'],
            'App\Module\\' => ['/app/module/src'],
            'Vendored\\'   => ['/base/vendor/pkg/src'],
        ]);

        self::assertSame(['App\Module', 'App'], $map->prefixes());
    }

    /**
     * Provide vendor directories as Composer reports them on Windows.
     *
     * @return iterable<string, array{string}>
     */
    public static function windowsVendorPaths(): iterable
    {
        yield 'backslashes' => ['C:\app\vendor\acme\pkg\src'];
        yield 'composer mixed separators' => ['C:\app\vendor/composer/../acme/pkg/src'];
    }

    /**
     * Test that Windows vendor paths are excluded and application paths kept.
     *
     * @param  string  $vendor
     * @return void
     */
    #[DataProvider('windowsVendorPaths')]
    public function testPrefixesExcludeWindowsVendorPaths(string $vendor): void
    {
        $map = new Psr4RootMap([
            'App\\'      => ['C:\app\src'],
            'Vendored\\' => [$vendor],
        ]);

        self::assertSame(['App'], $map->prefixes());
    }

    /**
     * Test that no Composer ClassLoader yields an empty prefix map.
     *
     * @return void
     */
    public function testFromComposerYieldsAnEmptyMapWithoutAClassLoader(): void
    {
        // Warm every class the call touches before the loader is taken away
        self::assertNotSame([], Psr4RootMap::fromComposer()->prefixes());

        $loaders = array_filter(
            spl_autoload_functions(),
            static fn (mixed $autoloader): bool => is_array($autoloader) && $autoloader[0] instanceof ClassLoader,
        );

        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }

        try {
            $map = Psr4RootMap::fromComposer();
        } finally {
            foreach (array_reverse($loaders) as $loader) {
                spl_autoload_register($loader, true, true);
            }
        }

        self::assertSame([], $map->all());
        self::assertSame([], $map->prefixes());
    }

    /**
     * Write a composer.json with the given contents to a temporary directory.
     *
     * @param  string  $contents
     * @return string
     */
    private function writeManifest(string $contents): string
    {
        $directory = sys_get_temp_dir() . '/api-toolkit-manifest-' . uniqid('', true);

        mkdir($directory);
        file_put_contents($directory . '/composer.json', $contents);

        $this->beforeApplicationDestroyed(static function () use ($directory): void {
            unlink($directory . '/composer.json');
            rmdir($directory);
        });

        return $directory . '/composer.json';
    }
}
