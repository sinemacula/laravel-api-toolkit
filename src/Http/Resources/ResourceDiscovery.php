<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use SineMacula\ApiToolkit\Config\ResourceSettings;

/**
 * Boot-time discovery of attribute-bound API resources.
 *
 * Serves the compiled catalogue from bootstrap/cache unless schemas are
 * validated.
 *
 * @phpstan-type Catalogue array{
 *     bindings: array<class-string, class-string>,
 *     resources: list<class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface>>,
 *     additional: array<class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface>, non-empty-list<class-string<\Illuminate\Database\Eloquent\Model>>>,
 * }
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ResourceDiscovery
{
    /** @var string The config key recording every resource found under the paths */
    public const string RESOURCES_KEY = 'api-toolkit.resources.discovered_resources';

    /** @var string The config key recording the bindings the merge added */
    public const string CONTRIBUTED_KEY = 'api-toolkit.resources.discovered_bindings';

    /** @var string The config key holding each additional resource's models */
    public const string ADDITIONAL_KEY = 'api-toolkit.resources.additional_resources';

    /** @var list<string> The config keys the merge writes, which are not settings */
    public const array INTERNAL_KEYS = [self::RESOURCES_KEY, self::CONTRIBUTED_KEY, self::ADDITIONAL_KEY];

    /**
     * Create a new resource discovery instance.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @return void
     */
    public function __construct(

        /** The application whose bootstrap cache holds the compiled map. */
        private Application $app,
    ) {}

    /**
     * Return the models of each additional resource, as the merge recorded
     * them.
     *
     * @return array<class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface>, non-empty-list<class-string<\Illuminate\Database\Eloquent\Model>>>
     */
    public static function additional(): array
    {
        $additional = Config::get(self::ADDITIONAL_KEY);

        /** @var array<class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface>, non-empty-list<class-string<\Illuminate\Database\Eloquent\Model>>> */
        return is_array($additional) ? $additional : [];
    }

    /**
     * Discover the model to resource bindings, preferring the compiled map.
     *
     * @return array<class-string, class-string>
     */
    public function discover(): array
    {
        return $this->catalogue()['bindings'];
    }

    /**
     * Merge the discovered bindings beneath the explicit resource map and
     * record the discovered resources.
     *
     * Records its bindings so later merges can tell them from explicit ones.
     *
     * @return void
     */
    public function merge(): void
    {
        $catalogue  = $this->catalogue();
        $discovered = $catalogue['bindings'];

        Config::set(self::RESOURCES_KEY, $catalogue['resources']);
        Config::set(self::ADDITIONAL_KEY, $catalogue['additional']);

        if ($discovered === [] && $this->contributedMap() === []) {
            return;
        }

        $explicit    = $this->explicitMap();
        $contributed = array_diff_key($discovered, $explicit);

        Config::set('api-toolkit.resources.resource_map', $explicit + $contributed);
        Config::set(self::CONTRIBUTED_KEY, $contributed);
    }

    /**
     * Scan the configured paths for bindings and resources, ignoring any
     * compiled catalogue.
     *
     * @return Catalogue
     */
    public function scan(): array
    {
        $paths = ResourceSettings::paths() ?? [app_path('Http/Resources'), ...(glob(app_path('*/Http/Resources')) ?: [])];

        return $this->scanFiles($this->files($paths));
    }

    /**
     * Get the path of the compiled discovery catalogue.
     *
     * @return string
     */
    public function cachePath(): string
    {
        return $this->app->bootstrapPath('cache/api-toolkit-resources.php');
    }

    /**
     * Get the configured resource map without the merge-contributed bindings.
     *
     * @return array<class-string, class-string>
     */
    public function explicitMap(): array
    {
        $map         = ResourceSettings::resourceMap();
        $contributed = $this->contributedMap();

        /** @var array<class-string, class-string> */
        return array_filter(
            $map,
            static fn (mixed $resource, mixed $model): bool => ($contributed[$model] ?? null) !== $resource,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Read the compiled catalogue, or scan when schemas are validated or there
     * is none.
     *
     * @return Catalogue
     */
    private function catalogue(): array
    {
        if (ResourceSettings::shouldValidateSchemas()) {
            return $this->scan();
        }

        return $this->cached() ?? $this->scan();
    }

    /**
     * Load the compiled discovery catalogue, or null when there is none.
     *
     * Not require_once, so each boot in a long-lived process reads it afresh.
     *
     * @return Catalogue|null
     *
     * @SuppressWarnings("php:S2003")
     * @SuppressWarnings("php:S4833")
     */
    private function cached(): ?array
    {
        $path = $this->cachePath();

        if (!is_file($path)) {
            return null;
        }

        try {
            $catalogue = require $path;
        } catch (\ErrorException) { // @phpstan-ignore catch.neverThrown
            // The error handler throws for a catalogue cleared after is_file().
            return null;
        }

        $complete = is_array($catalogue)
            && is_array($catalogue['bindings'] ?? null)
            && is_array($catalogue['resources'] ?? null)
            && is_array($catalogue['additional'] ?? null);

        /** @var Catalogue|null */
        return $complete ? $catalogue : null;
    }

    /**
     * Scan the given files and compile the discovered bindings and resources.
     *
     * A class that is not autoloadable is skipped.
     *
     * @param  array<int, string>  $files
     * @return Catalogue
     */
    private function scanFiles(array $files): array
    {
        $bindings   = [];
        $resources  = [];
        $additional = [];

        foreach ($this->declarations($files) as $declaration) {

            $bindings = $this->bindClass($bindings, $declaration);
            $models   = $declaration->additionalModels();

            if (!$declaration->isResource()) {
                continue;
            }

            $resources[] = $declaration->class;

            if ($models === []) {
                continue;
            }

            $additional[$declaration->class] = $models;
        }

        return ['bindings' => $bindings, 'resources' => $resources, 'additional' => $additional];
    }

    /**
     * Read the declaration of each autoloadable class in the given files.
     *
     * @param  array<int, string>  $files
     * @return array<class-string, \SineMacula\ApiToolkit\Http\Resources\ResourceDeclaration>
     */
    private function declarations(array $files): array
    {
        $declarations = [];

        foreach ($files as $file) {
            foreach ($this->classesFromFile($file) as $class) {

                if (!class_exists($class)) {
                    continue;
                }

                $declarations[$class] = new ResourceDeclaration($class);
            }
        }

        return $declarations;
    }

    /**
     * Merge the canonical bindings of the given declaration into the map.
     *
     * The first binding wins.
     *
     * @param  array<class-string, class-string>  $map
     * @param  \SineMacula\ApiToolkit\Http\Resources\ResourceDeclaration  $declaration
     * @return array<class-string, class-string>
     */
    private function bindClass(array $map, ResourceDeclaration $declaration): array
    {
        foreach ($declaration->canonicalModels() as $model) {

            if (isset($map[$model])) {
                $this->reportConflict($map, $declaration->class, $model);
                continue;
            }

            $diagnosis = $declaration->diagnose($model);

            if ($diagnosis !== null) {
                Log::warning($diagnosis);
                continue;
            }

            $map[$model] = $declaration->class;
        }

        return $map;
    }

    /**
     * Report a duplicate claim on an already-bound model.
     *
     * Silent for the same class or an explicit entry; fatal when validating.
     *
     * @param  array<class-string, class-string>  $map
     * @param  class-string  $class
     * @param  string  $model
     * @return void
     *
     * @throws \LogicException
     */
    private function reportConflict(array $map, string $class, string $model): void
    {
        if ($map[$model] === $class || array_key_exists($model, $this->explicitMap())) {
            return;
        }

        $message = sprintf(
            'Resource discovery found multiple resources for model [%s]: keeping [%s], ignoring [%s]. '
            . 'Declare the canonical resource in the resource_map, or the others with canonical: false.',
            $model,
            $map[$model],
            $class,
        );

        if (ResourceSettings::shouldValidateSchemas()) {
            throw new \LogicException($message);
        }

        Log::warning($message);
    }

    /**
     * Get the bindings the merge contributed to the configured resource map.
     *
     * @return array<class-string, class-string>
     */
    private function contributedMap(): array
    {
        $contributed = Config::get(self::CONTRIBUTED_KEY);

        /** @var array<class-string, class-string> */
        return is_array($contributed) ? $contributed : [];
    }

    /**
     * List every PHP file beneath the given paths in a deterministic order.
     *
     * @param  array<int, string>  $paths
     * @return array<int, string>
     */
    private function files(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            $files = array_merge($files, $this->listPhpFiles($path));
        }

        sort($files);

        return $files;
    }

    /**
     * List every PHP file beneath a single path.
     *
     * A missing path is skipped before the iterator is built, so the routine
     * absence of a default directory throws nothing at boot. A directory that
     * cannot be opened, or a subdirectory that cannot be read, is skipped.
     *
     * @param  string  $path
     * @return array<int, string>
     */
    private function listPhpFiles(string $path): array
    {
        if (!is_dir($path)) {
            return [];
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
        } catch (\UnexpectedValueException) {
            return [];
        }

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

        return $files;
    }

    /**
     * Read a file's contents, or null when it was removed mid-scan.
     *
     * @param  string  $file
     * @return string|null
     */
    private function readFileContents(string $file): ?string
    {
        try {
            $contents = file_get_contents($file);
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown
            // The error handler throws on the read warning for a removed file
            return null;
        }

        if ($contents === false) {
            return null;
        }

        return $contents;
    }

    /**
     * Resolve the fully qualified class names declared in the given file.
     *
     * Tokenises the file so scanning it has no side effects on the process.
     *
     * @param  string  $file
     * @return array<int, string>
     */
    private function classesFromFile(string $file): array
    {
        $contents = $this->readFileContents($file);

        if ($contents === null) {
            return [];
        }

        $tokens    = \PhpToken::tokenize($contents);
        $namespace = '';
        $previous  = null;
        $classes   = [];

        foreach ($tokens as $index => $token) {

            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->id === T_NAMESPACE) {
                $namespace = $this->namespaceFromTokens($tokens, $index) ?? $namespace;
            } elseif ($token->id === T_CLASS) {

                $class = $this->declaredNameFromTokens($tokens, $index, $previous);

                if ($class !== null) {
                    $classes[] = ltrim($namespace . '\\' . $class, '\\');
                }
            }

            $previous = $token;
        }

        return $classes;
    }

    /**
     * Resolve the name declared by the namespace keyword at the given index.
     *
     * @param  array<int, \PhpToken>  $tokens
     * @param  int  $index
     * @return string|null
     */
    private function namespaceFromTokens(array $tokens, int $index): ?string
    {
        for ($next = $index + 1; $next < count($tokens); $next++) {

            if ($tokens[$next]->isIgnorable()) {
                continue;
            }

            return in_array($tokens[$next]->id, [T_STRING, T_NAME_QUALIFIED], true)
                ? $tokens[$next]->text
                : null;
        }

        return null;
    }

    /**
     * Resolve the name declared by the class keyword at the given index.
     *
     * Null for a ::class reference, an anonymous class or a trailing keyword.
     *
     * @param  array<int, \PhpToken>  $tokens
     * @param  int  $index
     * @param  \PhpToken|null  $previous
     * @return string|null
     */
    private function declaredNameFromTokens(array $tokens, int $index, ?\PhpToken $previous): ?string
    {
        if (in_array($previous?->id, [T_DOUBLE_COLON, T_NEW], true)) {
            return null;
        }

        for ($next = $index + 1; $next < count($tokens); $next++) {

            if ($tokens[$next]->isIgnorable()) {
                continue;
            }

            return $tokens[$next]->id === T_STRING
                ? $tokens[$next]->text
                : null;
        }

        return null;
    }
}
