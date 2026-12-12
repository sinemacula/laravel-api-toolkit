<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Metadata;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use SineMacula\ApiToolkit\OpenApi\Exceptions\MetadataReadException;

/**
 * Maps PSR-4 namespace prefixes to their source directories.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class Psr4RootMap
{
    /** @var string The path fragment marking a directory as vendored. */
    private const string VENDOR = '/vendor/';

    /** @var string The message for a composer.json that cannot be read */
    private const string UNREADABLE_MESSAGE = 'Unable to read the application composer.json at [%s].';

    /** @var string The message for a composer.json that is not valid JSON */
    private const string INVALID_MESSAGE = 'The application composer.json at [%s] is not valid JSON: %s';

    /** @var string The message for a malformed autoload.psr-4 map */
    private const string MALFORMED_MESSAGE = 'The application composer.json at [%s] must map each autoload.psr-4 namespace prefix to a directory or a list of directories.';

    /**
     * Create a new PSR-4 root map from a prefix to directories map.
     *
     * @param  array<string, array<int, string>>  $prefixes
     * @return void
     */
    public function __construct(

        /** PSR-4 namespace prefix to source directories. */
        private array $prefixes,
    ) {}

    /**
     * Build a root map from the registered Composer autoloader.
     *
     * @return self
     */
    public static function fromComposer(): self
    {
        $loader = self::locateClassLoader();

        return new self($loader?->getPrefixesPsr4() ?? []);
    }

    /**
     * Build a root map from the autoload.psr-4 roots of the Composer root
     * package.
     *
     * @return self
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\MetadataReadException
     */
    public static function fromRootPackage(): self
    {
        $path = InstalledVersions::getRootPackage()['install_path'];

        return self::fromComposerJson((realpath($path) ?: $path) . '/composer.json');
    }

    /**
     * Build a root map from the autoload.psr-4 roots of a composer.json, never
     * its autoload-dev roots.
     *
     * @param  string  $file
     * @return self
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\MetadataReadException
     */
    public static function fromComposerJson(string $file): self
    {
        $contents = is_file($file) ? file_get_contents($file) : false;

        if ($contents === false) {
            throw new MetadataReadException(sprintf(self::UNREADABLE_MESSAGE, $file));
        }

        try {
            $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MetadataReadException(sprintf(self::INVALID_MESSAGE, $file, $exception->getMessage()), previous: $exception);
        }

        $autoload = is_array($manifest) ? ($manifest['autoload'] ?? []) : null;
        $psr4     = is_array($autoload) ? ($autoload['psr-4'] ?? []) : null;

        return new self(self::psr4Roots($psr4, dirname($file), $file));
    }

    /**
     * Return the raw PSR-4 prefix to directories map.
     *
     * @return array<string, array<int, string>>
     */
    public function all(): array
    {
        return $this->prefixes;
    }

    /**
     * Return the non-vendor namespace prefixes, longest first.
     *
     * @return array<int, string>
     */
    public function prefixes(): array
    {
        $prefixes = [];

        foreach ($this->prefixes as $prefix => $dirs) {
            if (!$this->hasNonVendorDir($dirs)) {
                continue;
            }

            $prefixes[] = rtrim($prefix, '\\');
        }

        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $prefixes;
    }

    /**
     * Locate the Composer ClassLoader among the registered SPL autoloaders.
     *
     * @return \Composer\Autoload\ClassLoader|null
     */
    private static function locateClassLoader(): ?ClassLoader
    {
        foreach (spl_autoload_functions() as $autoloader) {
            if (is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                return $autoloader[0];
            }
        }

        return null;
    }

    /**
     * Resolve an autoload.psr-4 map against the directory of its manifest.
     *
     * @param  mixed  $psr4
     * @param  string  $base
     * @param  string  $file
     * @return array<string, array<int, string>>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\MetadataReadException
     */
    private static function psr4Roots(mixed $psr4, string $base, string $file): array
    {
        if (!is_array($psr4)) {
            throw new MetadataReadException(sprintf(self::MALFORMED_MESSAGE, $file));
        }

        $roots = [];

        foreach ($psr4 as $prefix => $dirs) {
            foreach (is_array($dirs) ? $dirs : [$dirs] as $dir) {

                if (!is_string($prefix) || !is_string($dir)) {
                    throw new MetadataReadException(sprintf(self::MALFORMED_MESSAGE, $file));
                }

                $roots[$prefix][] = self::resolveDirectory($dir, $base);
            }
        }

        return $roots;
    }

    /**
     * Resolve an autoload directory against its manifest's directory, keeping
     * an absolute one as given, as Composer reads it.
     *
     * @param  string  $dir
     * @param  string  $base
     * @return string
     */
    private static function resolveDirectory(string $dir, string $base): string
    {
        $dir = strtr($dir, '\\', '/');

        if (str_starts_with($dir, '/') || substr($dir, 1, 1) === ':') {
            return $dir;
        }

        return $base . '/' . $dir;
    }

    /**
     * Determine whether the path lies beneath a vendor directory, whichever
     * separators the platform reports it with.
     *
     * @param  string  $path
     * @return bool
     */
    private static function isVendored(string $path): bool
    {
        return str_contains(str_replace('\\', '/', $path), self::VENDOR);
    }

    /**
     * Determine whether any of the given directories is non-vendor.
     *
     * A directory that does not exist is checked as given, so a synthetic root
     * is honoured.
     *
     * @param  array<int, string>  $dirs
     * @return bool
     */
    private function hasNonVendorDir(array $dirs): bool
    {
        foreach ($dirs as $dir) {

            $real = realpath($dir);
            $path = $real === false ? $dir : $real;

            if (!self::isVendored($path)) {
                return true;
            }
        }

        return false;
    }
}
