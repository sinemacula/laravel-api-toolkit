<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Checks the name and file an example directive declares.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class ExampleDeclaration
{
    /** The message for a name exported as a list index rather than a map key */
    private const string INTEGER_NAME_MESSAGE = '%s name must not be an integer, [%s] given';

    /** The message for a file that is not a relative path to a visible .json file */
    private const string FILE_MESSAGE = '%s file must be a relative path to a visible .json file inside the examples directory, [%s] given';

    /**
     * Assert that the name can key an examples map.
     *
     * @param  string  $kind
     * @param  string  $name
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public static function assertName(string $kind, string $name): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException($kind . ' must have a name');
        }

        if ((string) (int) $name === $name) {
            throw new \InvalidArgumentException(sprintf(self::INTEGER_NAME_MESSAGE, $kind, $name));
        }
    }

    /**
     * Assert that the path names a visible .json file beneath the directory it
     * is resolved against, without leaving it.
     *
     * @param  string  $kind
     * @param  string  $file
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public static function assertFile(string $kind, string $file): void
    {
        $hidden = array_filter(explode('/', $file), static fn (string $segment): bool => $segment === '' || str_starts_with($segment, '.'));

        if (!str_ends_with($file, '.json') || str_contains($file, '\\') || $hidden !== []) {
            throw new \InvalidArgumentException(sprintf(self::FILE_MESSAGE, $kind, $file));
        }
    }
}
