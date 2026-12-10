<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;

/**
 * The operation a page example is drawn for: its URL, the column its cursors
 * seek by and the most records its page may hold.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class PageTarget
{
    /** The origin a server URL naming no host is resolved against */
    private const string FALLBACK_ORIGIN = 'https://example.com';

    /** The column a cursor seeks by where the operation names none */
    private const string DEFAULT_COLUMN = 'id';

    /** A variable in a path template or server URL */
    private const string VARIABLE_PATTERN = '/\{([^{}]+)\}/';

    /**
     * Constructor.
     *
     * @param  string  $url
     * @param  string  $column
     * @param  int|null  $limit
     */
    public function __construct(

        /** The absolute URL of the operation, without a query. */
        public string $url,

        /** The column a cursor carries its boundary under, e.g. "users.id". */
        public string $column = self::DEFAULT_COLUMN,

        /** The most records a page may hold, null when the operation sets none. */
        public ?int $limit = null,
    ) {}

    /**
     * Resolve the target of an operation of a document: the URL of its first
     * server, else its path item's, else the document's, each variable at its
     * default and put on example.com when it names no host, followed by the
     * operation's path, each parameter at its example, else its schema's value,
     * and the maximum of its limit parameter.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator  $generator
     * @param  string  $path
     * @param  string  $verb
     * @param  string|null  $column
     * @return self
     */
    public static function of(SchemaDocument $schemas, ExampleGenerator $generator, string $path, string $verb, ?string $column = null): self
    {
        $item   = SchemaDocument::append('/paths', $path);
        $owners = [SchemaDocument::append($item, $verb), $item];
        $limit  = self::parameter($schemas, $owners, 'query', 'limit');
        $limit  = $limit === null ? null : $schemas->node($schemas->target($limit . '/schema') . '/maximum');

        $path = self::filled($path, static function (string $name) use ($schemas, $generator, $owners): ?string {

            $parameter = self::parameter($schemas, $owners, 'path', $name);

            if ($parameter === null) {
                return null;
            }

            $schema    = $parameter . '/schema';
            $generated = static fn (): mixed => is_array($schemas->node($schema)) ? $generator->example($schema, ExampleScope::REQUEST) : null;
            $value     = $schemas->node($parameter . '/example') ?? self::named($schemas, $parameter) ?? $generated();

            return is_scalar($value) ? rawurlencode((string) $value) : null;
        });

        return new self(self::origin($schemas, $owners) . $path, $column ?? self::DEFAULT_COLUMN, is_int($limit) ? $limit : null);
    }

    /**
     * Resolve the URL of the first server an owner lists, else the document's,
     * each variable at its default, over https when it is scheme-relative, on
     * example.com when it names no host.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  list<string>  $owners
     * @return string
     */
    private static function origin(SchemaDocument $schemas, array $owners): string
    {
        $url = '';

        foreach ([...$owners, ''] as $owner) {

            $server = $owner . '/servers/0';
            $found  = $schemas->node($server . '/url');

            if (is_string($found)) {

                $url = self::filled($found, static fn (string $name): mixed => $schemas->node(SchemaDocument::append($server . '/variables', $name) . '/default'));

                break;
            }
        }

        $parts = parse_url($url);

        $absolute = match (true) {
            isset($parts['scheme'], $parts['host']) => $url,
            str_starts_with($url, '//')             => 'https:' . $url,
            default                                 => self::FALLBACK_ORIGIN . '/' . ltrim($url, '/'),
        };

        return rtrim($absolute, '/');
    }

    /**
     * Find the pointer of the parameter an operation or its path item declares
     * by location and name, through its reference.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  list<string>  $owners
     * @param  string  $in
     * @param  string  $name
     * @return string|null
     */
    private static function parameter(SchemaDocument $schemas, array $owners, string $in, string $name): ?string
    {
        foreach ($owners as $owner) {
            foreach (array_keys((array) $schemas->node($owner . '/parameters')) as $index) {

                $pointer   = $schemas->target($owner . '/parameters/' . $index);
                $parameter = $schemas->node($pointer);

                if (is_array($parameter) && ($parameter['in'] ?? null) === $in && ($parameter['name'] ?? null) === $name) {
                    return $pointer;
                }
            }
        }

        return null;
    }

    /**
     * Read the value of a parameter's first named example, through its
     * reference.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  string  $parameter
     * @return mixed
     */
    private static function named(SchemaDocument $schemas, string $parameter): mixed
    {
        $names = array_keys((array) $schemas->node($parameter . '/examples'));

        if ($names === []) {
            return null;
        }

        return $schemas->node($schemas->target(SchemaDocument::append($parameter . '/examples', (string) $names[0])) . '/value');
    }

    /**
     * Fill each variable of a template with its value, leaving one that has
     * none as it is.
     *
     * @param  string  $template
     * @param  \Closure(string): mixed  $value
     * @return string
     */
    private static function filled(string $template, \Closure $value): string
    {
        return (string) preg_replace_callback(self::VARIABLE_PATTERN, static function (array $match) use ($value): string {

            $filled = $value($match[1]);

            return is_string($filled) ? $filled : $match[0];
        }, $template);
    }
}
