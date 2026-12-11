<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Metadata;

use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Exceptions\ApiException;

/**
 * Discovers the application's ApiException subclasses.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ApiExceptionDiscoverer
{
    /**
     * Create a new discoverer for the given PSR-4 roots.
     *
     * @param  array<string, array<int, string>>  $roots
     * @param  array<string, array<int, string>>  $installed
     * @param  array<int, string>  $extraNamespaces
     * @return void
     */
    public function __construct(

        /** PSR-4 namespace prefix to the application's source directories. */
        private array $roots,

        /** PSR-4 namespace prefix to every installed package's directories. */
        private array $installed = [],

        /** Namespaces within the installed prefixes to scan as well. */
        private array $extraNamespaces = [],
    ) {}

    /**
     * Build a discoverer for the application's roots, resolving the configured
     * extra namespaces against the registered Composer autoloader.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Metadata\Psr4RootMap  $application
     * @return self
     */
    public static function fromComposer(Psr4RootMap $application): self
    {
        return new self($application->all(), Psr4RootMap::fromComposer()->all(), OpenApiSettings::exceptionNamespaces());
    }

    /**
     * Discover every ApiException subclass across the configured roots.
     *
     * @return array<int, class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>>
     */
    public function discover(): array
    {
        $classes = [];

        foreach ($this->scanTargets() as [$prefix, $dir]) {
            foreach ($this->scan($prefix, $dir) as $class) {
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Resolve the prefix and directory pairs to scan.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function scanTargets(): array
    {
        $targets = [];

        foreach ($this->roots as $prefix => $dirs) {
            foreach ($this->realDirs($dirs) as $dir) {
                $targets[] = [$prefix, $dir];
            }
        }

        foreach ($this->extraNamespaces as $namespace) {

            $prefix = rtrim($namespace, '\\') . '\\';

            foreach ($this->realDirs($this->installedDirs($prefix)) as $dir) {
                $targets[] = [$prefix, $dir];
            }
        }

        return $targets;
    }

    /**
     * Resolve a namespace to its directory under each installed prefix that
     * holds it.
     *
     * @param  string  $namespace
     * @return array<int, string>
     */
    private function installedDirs(string $namespace): array
    {
        $dirs = [];

        foreach ($this->installed as $prefix => $roots) {

            if (!str_starts_with($namespace, $prefix)) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($namespace, strlen($prefix)));

            foreach ($roots as $root) {
                $dirs[] = $root . '/' . $relative;
            }
        }

        return $dirs;
    }

    /**
     * Reduce a directory list to its existing real paths.
     *
     * @param  array<int, string>  $dirs
     * @return array<int, string>
     */
    private function realDirs(array $dirs): array
    {
        return array_filter(array_map(realpath(...), $dirs), is_string(...));
    }

    /**
     * Scan one PSR-4 root, returning the qualifying exception classes.
     *
     * @param  string  $prefix
     * @param  string  $root
     * @return array<int, class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>>
     */
    private function scan(string $prefix, string $root): array
    {
        $classes = [];

        foreach ($this->phpFiles($root) as $file) {

            $class = $this->classFromPath($prefix, $root, $file);

            if (!$this->qualifies($class, $file)) {
                continue;
            }

            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * List every PHP file beneath the given root as a real path.
     *
     * @param  string  $root
     * @return array<int, string>
     */
    private function phpFiles(string $root): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );

        $files = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {

            if ($file->getExtension() !== 'php') {
                continue;
            }

            $real = $file->getRealPath();

            if ($real === false) {
                continue;
            }

            $files[] = $real;
        }

        sort($files);

        return $files;
    }

    /**
     * Derive the candidate FQCN for a file from its PSR-4 root.
     *
     * @param  string  $prefix
     * @param  string  $root
     * @param  string  $file
     * @return string
     */
    private function classFromPath(string $prefix, string $root, string $file): string
    {
        $relative = substr($file, strlen($root) + 1, -4);

        return ltrim(rtrim($prefix, '\\') . '\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative), '\\');
    }

    /**
     * Determine whether the candidate is an ApiException subclass with a CODE.
     *
     * An already-loaded file is not autoloaded, so a function-only file is
     * never re-included.
     *
     * @param  string  $class
     * @param  string  $file
     * @return bool
     *
     * @phpstan-assert-if-true class-string<\SineMacula\ApiToolkit\Exceptions\ApiException> $class
     *
     * @SuppressWarnings("php:S1181")
     */
    private function qualifies(string $class, string $file): bool
    {
        $autoload = !in_array($file, get_included_files(), true);

        try {
            if (!class_exists($class, $autoload)) {
                return false;
            }
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown
            return false;
        }

        return is_subclass_of($class, ApiException::class) && defined($class . '::CODE');
    }
}
