<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Examples;

use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Examples\Enums\ExampleScope;

/**
 * Shows a page of its operation's records in each generated example of a
 * response whose shape is a page.
 *
 * A shape listing its own values, whose list has no item schema, whose records'
 * keys do not ascend or whose page fails the body keeps its generated value.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ExamplePager
{
    /** The reference to the links of a length-aware page */
    private const string LENGTH_AWARE_LINKS = '#/components/schemas/' . EnvelopeBuilder::PAGINATION_LINKS_SCHEMA_NAME;

    /** The reference to the links of a cursor page */
    private const string CURSOR_LINKS = '#/components/schemas/' . EnvelopeBuilder::CURSOR_PAGINATION_LINKS_SCHEMA_NAME;

    /** @var \SineMacula\ApiToolkit\OpenApi\Examples\ShapeUnionFinder The finder of a body's shapes. */
    private ShapeUnionFinder $unions;

    /** @var \SineMacula\ApiToolkit\OpenApi\Examples\LiteralValues The reader of the values a shape lists. */
    private LiteralValues $literals;

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\SchemaDocument  $schemas
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\ExampleGenerator  $generator
     * @param  array<string, array<string, string>>  $cursorColumns
     */
    public function __construct(

        /** The document the bodies belong to. */
        private SchemaDocument $schemas,

        /** The generator of the page's records. */
        private ExampleGenerator $generator,

        /** The column each operation's cursors seek by, by path and verb. */
        private array $cursorColumns = [],
    ) {
        $this->unions   = new ShapeUnionFinder($schemas);
        $this->literals = new LiteralValues;
    }

    /**
     * Show a page of its operation's records in each example of a response body
     * whose shape is a page, the examples named as generated, one per shape.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Body  $body
     * @param  array<string, array{summary?: string, value: mixed}>  $examples
     * @return array<string, array{summary?: string, value: mixed}>
     */
    public function page(Body $body, array $examples): array
    {
        if ($body->scope !== ExampleScope::RESPONSE) {
            return $examples;
        }

        $pointer = $body->schemaPointer();
        $target  = null;

        foreach (array_combine(array_keys($examples), $this->unions->find($pointer)[1] ?? [$pointer]) as $name => $shape) {

            $shape = $this->schemas->target($shape);
            $links = $this->links($shape);

            if ($links === null) {
                continue;
            }

            $target ??= $this->target($body);

            $examples[$name]['value'] = $this->paged($pointer, $shape, $links, $examples[$name]['value'], $target);
        }

        return $examples;
    }

    /**
     * Read the reference to the links of a page shape, null for a shape that is
     * no page, lists its own values or whose list has no item schema.
     *
     * @param  string  $shape
     * @return string|null
     */
    private function links(string $shape): ?string
    {
        $links  = $this->schemas->node($shape . '/properties/links/$ref');
        $listed = [...$this->literals->listed((array) $this->schemas->node($shape))];

        if (!in_array($links, [self::LENGTH_AWARE_LINKS, self::CURSOR_LINKS], true) || $listed !== [] || !is_array($this->schemas->node($this->items($shape)))) {
            return null;
        }

        return $links;
    }

    /**
     * Turn a page shape's value into a page of the target's records, unless a
     * record has no value, their keys do not ascend or the page fails the body.
     *
     * @param  string  $pointer
     * @param  string  $shape
     * @param  string  $links
     * @param  mixed  $value
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\PageTarget  $target
     * @return mixed
     */
    private function paged(string $pointer, string $shape, string $links, mixed $value, PageTarget $target): mixed
    {
        $page    = new PageExample($target);
        $records = array_map(fn (int $ordinal): mixed => $this->generator->example($this->items($shape), ExampleScope::RESPONSE, $ordinal), $page->ordinals());

        if (array_filter($records, static fn (mixed $record): bool => $record instanceof MissingValue) !== [] || !$page->ascends($records)) {
            return $value;
        }

        $paged = (object) [...(array) $value, ...($links === self::LENGTH_AWARE_LINKS ? $page->lengthAware($records) : $page->cursor($records))];

        return $this->schemas->mismatch($paged, $pointer) === null ? $paged : $value;
    }

    /**
     * Resolve the operation a body's page is drawn for.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Examples\Body  $body
     * @return \SineMacula\ApiToolkit\OpenApi\Examples\PageTarget
     */
    private function target(Body $body): PageTarget
    {
        [, $path, $verb] = $body->keys;

        return PageTarget::of($this->schemas, $this->generator, (string) $path, (string) $verb, $this->cursorColumns[$path][$verb] ?? null);
    }

    /**
     * Build the pointer of the item schema of a page shape's list.
     *
     * @param  string  $shape
     * @return string
     */
    private function items(string $shape): string
    {
        return $this->schemas->target($shape . '/properties/data') . '/items';
    }
}
