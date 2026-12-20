<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Schema;

use Illuminate\Routing\Route;

/**
 * Translates a route parameter's `where` constraint to a JSON Schema.
 *
 * A pattern is exported only inside the subset that matches identically under
 * PCRE and ECMA-262; any other pattern yields no schema. A helper's pattern
 * alternated with literals, such as `me|` and whereUuid's, is any of their
 * schemas.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RoutePatternTranslator
{
    /** One token of the portable subset: class, escape, group, alternation, quantifier or literal */
    private const string PORTABLE_TOKEN = '/\G(?:'
        . '\[(?!\^?\])\^?(?:[^\\\\\[\]]|\\\[\^$\\\.*+?()\[\]{}|\/-])+\]'
        . '|\\\[\^$\\\.*+?()\[\]{}|\/]'
        . '|\((?:\?:)?|\)|\|'
        . '|(?:[*+?]|\{[0-9]+(?:,[0-9]*)?\})\??'
        . '|[^\\\\\^$.|?*+()\[\]{}]'
        . ')/u';

    /** The characters that stop an alternative being a literal value */
    private const string METACHARACTERS = '\^$.?*+()[]{}';

    /** The characters a quantifier token starts with */
    private const string QUANTIFIERS = '*+?{';

    /** The characters a token starts with when no quantifier may follow it */
    private const string UNQUANTIFIABLE = '*+?{(|';

    /** @var string The pattern Laravel's whereUlid applies */
    private string $ulid;

    /** @var array<string, array<string, mixed>> The schema of each helper's pattern, keyed by the pattern */
    private array $helpers;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $uuid       = self::helperPattern(static fn (Route $route): Route => $route->whereUuid('p'));
        $number     = self::helperPattern(static fn (Route $route): Route => $route->whereNumber('p'));
        $this->ulid = self::helperPattern(static fn (Route $route): Route => $route->whereUlid('p'));

        $this->helpers = [
            $uuid       => $this->uuidSchema(),
            $this->ulid => $this->ulidSchema(),
            $number     => ['type' => 'integer', 'minimum' => 0],
        ];
    }

    /**
     * Translate a constraint to a schema, or null outside the portable subset.
     *
     * @param  string  $pattern
     * @return array<string, mixed>|null
     */
    public function translate(string $pattern): ?array
    {
        $literals = $this->literals($pattern);
        $pattern  = $this->stripAnchors($pattern);
        $aliased  = $this->aliasedHelperSchema($pattern);

        return match (true) {
            $pattern === ''                 => null,
            isset($this->helpers[$pattern]) => $this->helpers[$pattern],
            $literals !== null              => ['type' => 'string', 'enum' => $literals],
            $aliased  !== null              => $aliased,
            $this->isPortable($pattern)     => $this->patternSchema($pattern),
            default                         => null,
        };
    }

    /**
     * List the values a constraint of literal alternatives accepts, or null
     * when it is not one.
     *
     * @param  string  $pattern
     * @return non-empty-list<string>|null
     */
    public function literals(string $pattern): ?array
    {
        $pattern = $this->stripAnchors($pattern);

        return $this->isLiteralList($pattern) ? array_values(array_unique(explode('|', $pattern))) : null;
    }

    /**
     * Return the schema of a UUID, as whereUuid accepts it.
     *
     * @return array<string, mixed>
     */
    public function uuidSchema(): array
    {
        return ['type' => 'string', 'format' => 'uuid'];
    }

    /**
     * Return the schema of a ULID, as whereUlid accepts it.
     *
     * @return array<string, mixed>
     */
    public function ulidSchema(): array
    {
        return ['type' => 'string', 'format' => 'ulid'] + $this->patternSchema($this->ulid);
    }

    /**
     * Read the pattern a Laravel constraint helper applies to a parameter.
     *
     * @param  \Closure(\Illuminate\Routing\Route): \Illuminate\Routing\Route  $helper
     * @return string
     */
    private static function helperPattern(\Closure $helper): string
    {
        $pattern = $helper(new Route('GET', '{p}', []))->wheres['p'];

        assert(is_string($pattern));

        return $pattern;
    }

    /**
     * Strip one leading and one trailing anchor, as the route compiler does.
     *
     * @param  string  $pattern
     * @return string
     */
    private function stripAnchors(string $pattern): string
    {
        if (str_starts_with($pattern, '^')) {
            $pattern = substr($pattern, 1);
        } elseif (str_starts_with($pattern, '\A')) {
            $pattern = substr($pattern, 2);
        }

        if (str_ends_with($pattern, '$')) {
            return substr($pattern, 0, -1);
        }

        return strpos($pattern, '\z') === strlen($pattern) - 2 ? substr($pattern, 0, -2) : $pattern;
    }

    /**
     * Build the schema of a pattern alternating helper patterns with literals:
     * any of the helpers' schemas, then of the literals, or null when an
     * alternative is neither or no helper's pattern is among them.
     *
     * @param  string  $pattern
     * @return array{anyOf: non-empty-list<array<string, mixed>>}|null
     */
    private function aliasedHelperSchema(string $pattern): ?array
    {
        $helpers  = [];
        $literals = [];

        foreach (explode('|', $pattern) as $alternative) {

            if (isset($this->helpers[$alternative])) {
                $helpers[$alternative] = $this->helpers[$alternative];

                continue;
            }

            if (!$this->isLiteralList($alternative)) {
                return null;
            }

            $literals[] = $alternative;
        }

        if ($helpers === []) {
            return null;
        }

        $enum = $literals === [] ? [] : [['type' => 'string', 'enum' => array_values(array_unique($literals))]];

        return ['anyOf' => [...array_values($helpers), ...$enum]];
    }

    /**
     * Determine whether every alternative of the pattern is a literal.
     *
     * @param  string  $pattern
     * @return bool
     */
    private function isLiteralList(string $pattern): bool
    {
        foreach (explode('|', $pattern) as $alternative) {
            if ($alternative === '' || strpbrk($alternative, self::METACHARACTERS) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether the pattern lies inside the portable subset.
     *
     * @param  string  $pattern
     * @return bool
     */
    private function isPortable(string $pattern): bool
    {
        if (preg_match_all(self::PORTABLE_TOKEN, $pattern, $matches) === false || implode('', $matches[0]) !== $pattern) {
            return false;
        }

        $depth        = 0;
        $quantifiable = false;

        foreach ($matches[0] as $token) {

            $kind = $token[0];

            $depth += match ($kind) {
                '('     => 1,
                ')'     => -1,
                default => 0,
            };

            if ($depth < 0 || (!$quantifiable && str_contains(self::QUANTIFIERS, $kind))) {
                return false;
            }

            $quantifiable = !str_contains(self::UNQUANTIFIABLE, $kind);
        }

        return $depth === 0;
    }

    /**
     * Build the string schema matching the whole value against the pattern.
     *
     * @param  string  $pattern
     * @return array<string, mixed>
     */
    private function patternSchema(string $pattern): array
    {
        return ['type' => 'string', 'pattern' => '^' . (str_contains($pattern, '|') ? '(?:' . $pattern . ')' : $pattern) . '$'];
    }
}
