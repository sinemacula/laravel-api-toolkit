<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Metadata;

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\ApiException;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\Exceptions\NotFoundException;
use SineMacula\ApiToolkit\OpenApi\Metadata\ApiExceptionDiscoverer;
use SineMacula\ApiToolkit\OpenApi\Metadata\Psr4RootMap;
use Tests\Fixtures\Enums\AppErrorCode;
use Tests\Fixtures\Exceptions\ServiceExecutionException;
use Tests\Fixtures\Exceptions\WidgetFailureException;
use Tests\Fixtures\Exceptions\WidgetLockedException;
use Tests\Fixtures\Exceptions\WidgetSealedException;
use Tests\TestCase;

/**
 * Tests for the ApiExceptionDiscoverer.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApiExceptionDiscoverer::class)]
final class ApiExceptionDiscovererTest extends TestCase
{
    /**
     * Test that an application ApiException is discovered, siblings ignored.
     *
     * @return void
     */
    public function testDiscoversApiExceptionsAndIgnoresOthers(): void
    {
        $directory = $this->fixtureExceptionsDirectory();

        $discoverer = new ApiExceptionDiscoverer(['Tests\Fixtures\Exceptions\\' => [$directory]]);

        $discovered = $discoverer->discover();

        self::assertContains(WidgetFailureException::class, $discovered);
        self::assertNotContains(ServiceExecutionException::class, $discovered);
    }

    /**
     * Test that a dangling symlink beside an exception does not halt discovery.
     *
     * @return void
     */
    public function testDanglingSymlinkDoesNotHaltDiscovery(): void
    {
        $directory = sys_get_temp_dir() . '/api-toolkit-dangling-' . uniqid('', true);

        mkdir($directory, 0777, true);
        file_put_contents($directory . '/WidgetFailureException.php', "<?php\n");
        symlink($directory . '/Removed.php', $directory . '/Dangling.php');

        try {
            $discoverer = new ApiExceptionDiscoverer(['Tests\Fixtures\Exceptions\\' => [$directory]]);

            self::assertSame([WidgetFailureException::class], $discoverer->discover());
        } finally {
            unlink($directory . '/Dangling.php');
            unlink($directory . '/WidgetFailureException.php');
            rmdir($directory);
        }
    }

    /**
     * Test that a discoverer with no roots discovers nothing.
     *
     * @return void
     */
    public function testDiscoversNothingWithoutRoots(): void
    {
        self::assertSame([], (new ApiExceptionDiscoverer([]))->discover());
    }

    /**
     * Test that a root that does not exist is skipped rather than raising.
     *
     * @return void
     */
    public function testIgnoresNonExistentRoots(): void
    {
        $discoverer = new ApiExceptionDiscoverer([
            'App\\' => [sys_get_temp_dir() . '/api-toolkit-missing-' . uniqid('', true)],
        ]);

        self::assertSame([], $discoverer->discover());
    }

    /**
     * Test that an autoload error leaves a candidate unqualified.
     *
     * @return void
     */
    public function testToleratesAutoloadFailures(): void
    {
        $directory = sys_get_temp_dir() . '/api-toolkit-throwing-' . uniqid('', true);

        mkdir($directory, 0777, true);
        file_put_contents($directory . '/Boom.php', "<?php\n");

        $autoloader = static function (string $class): void {
            if ($class === 'Tests\Fixtures\Throwing\Boom') {
                throw new \RuntimeException('autoload exploded');
            }
        };

        spl_autoload_register($autoloader);

        try {

            $discoverer = new ApiExceptionDiscoverer(['Tests\Fixtures\Throwing\\' => [$directory]]);

            self::assertSame([], $discoverer->discover());

        } finally {
            spl_autoload_unregister($autoloader);
            unlink($directory . '/Boom.php');
            rmdir($directory);
        }
    }

    /**
     * Test that a development and a no-dev install discover the same
     * exceptions, never scanning or loading the autoload-dev roots.
     *
     * @return void
     */
    public function testDevelopmentAndNoDevInstallsDiscoverTheSameExceptions(): void
    {
        $namespace = 'Discovered' . uniqid();
        $base      = $this->temporaryDirectory();

        mkdir($base . '/app');
        mkdir($base . '/tests');

        file_put_contents($base . '/composer.json', json_encode([
            'autoload'     => ['psr-4' => [$namespace . '\App\\' => 'app/']],
            'autoload-dev' => ['psr-4' => [$namespace . '\Tests\\' => 'tests/']],
        ], JSON_THROW_ON_ERROR));

        $this->writeException($base . '/app', $namespace . '\App', 'OrderFailedException');
        $this->writeException($base . '/tests', $namespace . '\Tests', 'OrderFakedException');

        $application = Psr4RootMap::fromComposerJson($base . '/composer.json');
        $discover    = static fn (): array => ApiExceptionDiscoverer::fromComposer($application)->discover();

        // A loaded class stays loaded, so the no-dev install runs first
        $noDev       = $this->withLoader([$namespace . '\App\\' => $base . '/app'], $discover);
        $development = $this->withLoader([$namespace . '\App\\' => $base . '/app', $namespace . '\Tests\\' => $base . '/tests'], $discover);

        self::assertSame([$namespace . '\App\OrderFailedException'], $noDev);
        self::assertSame($noDev, $development);
        self::assertFalse(class_exists($namespace . '\Tests\OrderFakedException', false));
    }

    /**
     * Test that a file under a fallback root derives an unqualified class.
     *
     * @return void
     */
    public function testFallbackPrefixDerivesAnUnqualifiedClass(): void
    {
        $class     = 'DiscoveredFailure' . uniqid();
        $directory = $this->temporaryDirectory();

        $this->writeException($directory, null, $class);

        $discovered = $this->withLoader(['' => $directory], static fn (): array => (new ApiExceptionDiscoverer(['' => [$directory]]))->discover());

        self::assertSame([$class], $discovered);
    }

    /**
     * Test that an extra namespace is resolved against the installed roots.
     *
     * @return void
     */
    public function testExtraNamespaceResolvesAgainstTheInstalledRoots(): void
    {
        $installed = ['Tests\Fixtures\Exceptions\\' => [$this->fixtureExceptionsDirectory()]];

        self::assertSame([], (new ApiExceptionDiscoverer([], $installed))->discover());
        self::assertSame(
            [WidgetFailureException::class, WidgetLockedException::class, WidgetSealedException::class],
            (new ApiExceptionDiscoverer([], $installed, ['Tests\Fixtures\Exceptions']))->discover(),
        );
    }

    /**
     * Test that a fully qualified extra namespace resolves as its unqualified
     * form does.
     *
     * @return void
     */
    public function testFullyQualifiedExtraNamespaceResolvesAgainstTheInstalledRoots(): void
    {
        $installed = ['Tests\Fixtures\Exceptions\\' => [$this->fixtureExceptionsDirectory()]];

        self::assertSame(
            [WidgetFailureException::class, WidgetLockedException::class, WidgetSealedException::class],
            (new ApiExceptionDiscoverer([], $installed, ['\Tests\Fixtures\Exceptions\\']))->discover(),
        );
    }

    /**
     * Test that an extra namespace below an installed prefix scans only its own
     * directory under that prefix's root.
     *
     * @return void
     */
    public function testExtraNamespaceBelowAnInstalledPrefixScansItsDirectory(): void
    {
        $installed = ['Tests\\' => [dirname($this->fixtureExceptionsDirectory(), 2)]];

        self::assertSame(
            [WidgetFailureException::class, WidgetLockedException::class, WidgetSealedException::class],
            (new ApiExceptionDiscoverer([], $installed, ['Tests\Fixtures\Exceptions\\']))->discover(),
        );
    }

    /**
     * Test that an extra namespace is not resolved under an installed prefix it
     * does not start with.
     *
     * @return void
     */
    public function testExtraNamespaceIgnoresAnInstalledPrefixItIsNotWithin(): void
    {
        // The same length as Tests\Fixtures\, so a misresolved path would exist
        $installed = ['Other\Packages\\' => [dirname($this->fixtureExceptionsDirectory())]];

        self::assertSame([], (new ApiExceptionDiscoverer([], $installed, ['Tests\Fixtures\Exceptions\\']))->discover());
    }

    /**
     * Test that a class reached by two roots is reported once.
     *
     * @return void
     */
    public function testExtraNamespaceDoesNotDuplicateAnApplicationRoot(): void
    {
        $prefixes = ['Tests\Fixtures\Exceptions\\' => [$this->fixtureExceptionsDirectory()]];

        $discovered = (new ApiExceptionDiscoverer($prefixes, $prefixes, ['Tests\Fixtures\Exceptions\\']))->discover();

        self::assertCount(1, array_keys($discovered, WidgetFailureException::class, true));
    }

    /**
     * Test that fromComposer reads the extra namespaces.
     *
     * @return void
     */
    public function testFromComposerReadsConfiguredExtraNamespaces(): void
    {
        self::assertNotContains(NotFoundException::class, ApiExceptionDiscoverer::fromComposer(new Psr4RootMap([]))->discover());

        config()->set('api-toolkit.openapi.exception_namespaces', ['SineMacula\ApiToolkit\\']);

        self::assertContains(NotFoundException::class, ApiExceptionDiscoverer::fromComposer(new Psr4RootMap([]))->discover());
    }

    /**
     * Test that fromComposer fails for extra namespaces that are not a list of
     * names, rather than dropping them.
     *
     * @return void
     */
    public function testFromComposerRefusesMalformedExtraNamespaces(): void
    {
        config()->set('api-toolkit.openapi.exception_namespaces', ['SineMacula\ApiToolkit\\', 123]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The api-toolkit.openapi.exception_namespaces.1 setting must be a non-empty string; [123] given.');

        ApiExceptionDiscoverer::fromComposer(new Psr4RootMap([]));
    }

    /**
     * Test that an extra namespace matching no PSR-4 root scans nothing.
     *
     * @return void
     */
    public function testUnregisteredExtraNamespaceIsIgnored(): void
    {
        $prefixes = ['Tests\Fixtures\Exceptions\\' => [$this->fixtureExceptionsDirectory()]];

        self::assertSame([], (new ApiExceptionDiscoverer([], $prefixes, ['Unregistered\Package\\']))->discover());
    }

    /**
     * Test that an extra namespace skips a missing directory of its prefix and
     * scans the next.
     *
     * @return void
     */
    public function testExtraNamespaceSkipsADirectoryThatDoesNotExist(): void
    {
        $missing   = sys_get_temp_dir() . '/api-toolkit-extra-missing-' . uniqid('', true);
        $installed = ['Tests\Fixtures\Exceptions\\' => [$missing, $this->fixtureExceptionsDirectory()]];

        $discovered = (new ApiExceptionDiscoverer([], $installed, ['Tests\Fixtures\Exceptions\\']))->discover();

        self::assertSame([WidgetFailureException::class, WidgetLockedException::class, WidgetSealedException::class], $discovered);
    }

    /**
     * Resolve the directory holding the fixture exceptions.
     *
     * @return string
     */
    private function fixtureExceptionsDirectory(): string
    {
        $file = (new \ReflectionClass(WidgetFailureException::class))->getFileName();

        self::assertIsString($file);

        return dirname($file);
    }

    /**
     * Run the callback with a Composer loader for the given roots registered
     * ahead of every other.
     *
     * @param  array<string, string>  $roots
     * @param  callable(): array<int, string>  $callback
     * @return array<int, string>
     */
    private function withLoader(array $roots, callable $callback): array
    {
        $loader = new ClassLoader;

        foreach ($roots as $prefix => $directory) {
            $loader->addPsr4($prefix, $directory);
        }

        $loader->register(true);

        try {
            return $callback();
        } finally {
            $loader->unregister();
        }
    }

    /**
     * Write an ApiException subclass declaring a CODE into the directory.
     *
     * @param  string  $directory
     * @param  string|null  $namespace
     * @param  string  $class
     * @return void
     */
    private function writeException(string $directory, ?string $namespace, string $class): void
    {
        $declaration = $namespace === null ? '' : 'namespace ' . $namespace . ";\n";

        $source = sprintf(
            "<?php\n%sfinal class %s extends \\%s { public const CODE = \\%s::WIDGET_FAILURE; }\n",
            $declaration,
            $class,
            ApiException::class,
            AppErrorCode::class,
        );

        file_put_contents($directory . '/' . $class . '.php', $source);
    }

    /**
     * Create a temporary directory removed with the application.
     *
     * @return string
     */
    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/api-toolkit-discoverer-' . uniqid('', true);

        mkdir($directory);

        $this->beforeApplicationDestroyed(static function () use ($directory): void {
            (new Filesystem)->deleteDirectory($directory);
        });

        return $directory;
    }
}
