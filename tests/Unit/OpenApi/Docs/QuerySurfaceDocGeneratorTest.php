<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Contracts\SchemaIntrospectionProvider;
use SineMacula\ApiToolkit\Enums\Capability;
use SineMacula\ApiToolkit\Enums\SearchStrategy;
use SineMacula\ApiToolkit\Exceptions\QueryTooExpensiveException;
use SineMacula\ApiToolkit\OpenApi\Docs\Module;
use SineMacula\ApiToolkit\OpenApi\Docs\ModuleSectionGrouper;
use SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryRelationDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QueryScopeDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor;
use SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceReader;
use SineMacula\ApiToolkit\Query\PageSize;
use SineMacula\ApiToolkit\Repositories\Criteria\OperatorRegistry;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\OpenApi\MappedModuleResolver;
use Tests\Fixtures\Resources\OrganizationResource;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\PublicUserResource;
use Tests\Fixtures\Resources\SortableUserResource;
use Tests\Fixtures\Resources\TagResource;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the query surface documentation generator.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(QuerySurfaceDocGenerator::class)]
final class QuerySurfaceDocGeneratorTest extends TestCase
{
    /**
     * Test that the generator emits the banner and heading.
     *
     * @return void
     */
    public function testEmitsBannerAndHeading(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringStartsWith('<!-- This file is auto-generated.', $markdown);
        self::assertStringContainsString("\n# Query Surface Reference\n", $markdown);
        self::assertStringEndsWith("\n", $markdown);
    }

    /**
     * Test that the note names only parameters a column key is sent under.
     *
     * @return void
     */
    public function testKeyNoteNamesOnlyTheParametersAKeyIsSentUnder(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString(
            'Key is the name to send in `filters` and `order`, and the column a `search` matches on.',
            $markdown,
        );
        self::assertStringNotContainsString('send in `filters`, `order`, and `search`', $markdown);
    }

    /**
     * Test that the note calls an index-backed order the resource's claim.
     *
     * @return void
     */
    public function testOrderNoteSaysWhatIndexBackedClaims(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString(
            'An order reads as Index-backed where the resource recorded no exemption for it; the index itself is proven by schema validation,',
            $markdown,
        );
    }

    /**
     * Test that the order note says how every page keeps a total order.
     *
     * @return void
     */
    public function testOrderNoteSaysHowEveryPageKeepsATotalOrder(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString(
            'Every page is ordered by the key last, in the last direction, so tied rows never repeat or go missing; a cursor-paginated '
            . 'read refuses random order, an aggregate or relation key, and any column that admits null.',
            $markdown,
        );
    }

    /**
     * Test that a note says what the relevance order ranks by and needs.
     *
     * @return void
     */
    public function testRelevanceNoteSaysWhatTheOrderRanksByAndNeeds(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString(
            "any column that admits null.\n\n`order=relevance` ranks rows by how closely they match `search`: the whole value, then the "
            . 'start, then the start of a word, then anywhere; it needs `search` and offset pagination.',
            $markdown,
        );
    }

    /**
     * Test that the page-size ceiling is tabled with the structural caps.
     *
     * @return void
     */
    public function testPageSizeCeilingIsTabledAlongsideTheStructuralCaps(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_limit' => 100], []);

        self::assertStringContainsString(
            '| `max_limit` | 100 | The records one page may carry, asked for with `limit`. |',
            $markdown,
        );
    }

    /**
     * Test that a column without dispatchable operators answers no filter.
     *
     * @return void
     */
    public function testColumnWithNoOperatorsIsTabledAsAnsweringNoFilter(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(property: 'notes', column: 'notes', sortable: true),
        ])], [], []);

        self::assertStringContainsString('| `notes` | `notes` | - | - | Index-backed | - |', $markdown);
    }

    /**
     * Test that each structural cap is tabled with its value and meaning.
     *
     * @return void
     */
    public function testRequestLimitsTableCarriesEachCapAndItsValue(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_nodes' => 100, 'max_offset' => 10000], []);

        self::assertStringContainsString("\n\n## Request Limits\n", $markdown);
        self::assertStringContainsString("| Limit | Value | Bounds |\n| --- | --- | --- |\n", $markdown);
        self::assertStringContainsString('| `max_nodes` | 100 | The keys a filter visits in total. |', $markdown);
        self::assertStringContainsString('| `max_offset` | 10000 | The rows a paginated read may scan past to reach its page, and so how far its total counts. |', $markdown);
    }

    /**
     * Test that a cap configured off is reported as disabled, not zero.
     *
     * @return void
     */
    public function testDisabledCapIsReportedAsDisabled(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_depth' => 0], []);

        self::assertStringContainsString('| `max_depth` | Disabled |', $markdown);
    }

    /**
     * Test that a cap without a description is still tabled with its value.
     *
     * @return void
     */
    public function testUndescribedCapIsStillTabledWithItsValue(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_something' => 7], []);

        self::assertStringContainsString('| `max_something` | 7 | - |', $markdown);
    }

    /**
     * Test that the search term bounds are tabled under their reading names.
     *
     * @return void
     */
    public function testSearchTermBoundsTableCarriesEachBound(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], [
            'min_word_length' => 3,
            'max_length'      => 128,
            'max_words'       => 10,
        ]);

        self::assertStringContainsString("\n\n## Search Term Bounds\n", $markdown);
        self::assertStringContainsString('| Shortest word, in characters | 3 |', $markdown);
        self::assertStringContainsString('| Longest term, in characters | 128 |', $markdown);
        self::assertStringContainsString('| Most whitespace-separated words | 10 |', $markdown);
    }

    /**
     * Test that a bound without a reading name falls back to its own name.
     *
     * @return void
     */
    public function testUnnamedBoundFallsBackToItsOwnName(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], ['max_phrases' => 2]);

        self::assertStringContainsString('| max_phrases | 2 |', $markdown);
    }

    /**
     * Test that the rejection section carries the status, code and meta keys.
     *
     * @return void
     */
    public function testRejectionSectionCarriesTheStatusCodeAndMetaKeys(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_in_items' => 500], []);

        self::assertStringContainsString("\n\n## Over-Budget Rejection\n", $markdown);
        self::assertStringContainsString('"status": 422,', $markdown);
        self::assertStringContainsString('"code": 10201,', $markdown);
        self::assertStringContainsString('"reason": "max_in_items",', $markdown);
        self::assertStringContainsString('"limit": 500,', $markdown);
        self::assertStringContainsString('"actual": 501', $markdown);
    }

    /**
     * Test that an unreported bound reads as no bound in the rejection.
     *
     * @return void
     */
    public function testRejectionExampleReportsNothingForAnUnreportedBound(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString('"limit": 0,', $markdown);
        self::assertStringContainsString('"actual": 1', $markdown);
    }

    /**
     * Test that the worked rejection reads the bound from the limits table.
     *
     * @return void
     */
    public function testRejectionExampleTracksTheConfiguredBound(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_in_items' => 50], []);

        self::assertStringContainsString('| `max_in_items` | 50 |', $markdown);
        self::assertStringContainsString('"limit": 50,', $markdown);
        self::assertStringContainsString('"actual": 51', $markdown);
        self::assertStringNotContainsString('500', $markdown);
    }

    /**
     * Test that the worked rejection carries the meta its error code declares.
     *
     * @return void
     */
    public function testRejectionExampleCarriesTheDeclaredMeta(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_in_items' => 50], []);

        self::assertSame(1, preg_match('/```json\n(.*?)\n```/s', $markdown, $block));

        $meta    = json_decode($block[1], true, 512, JSON_THROW_ON_ERROR)['error']['meta'];
        $reasons = QueryTooExpensiveException::metaSchema()['properties']['reason']['enum'];

        self::assertIsArray($meta);
        self::assertIsArray($reasons);
        self::assertSame(QueryTooExpensiveException::metaSchema()['required'], array_keys($meta));
        self::assertContains($meta['reason'], $reasons);
    }

    /**
     * Test that the rejection section explains every envelope meta key.
     *
     * @return void
     */
    public function testRejectionSectionExplainsWhatTheEnvelopeReports(): void
    {
        $markdown = $this->combinedGenerator()->generate([], [], []);

        self::assertStringContainsString(
            'A request over one of these limits is answered with the standard error envelope, whose `meta` names the limit,'
            . "\nthe parameter at fault, the position within it, and the value supplied:",
            $markdown,
        );

        self::assertStringContainsString(
            'The `reason` names the limit as the table above spells it, and the `pointer` is empty where a limit bounds'
            . "\na parameter as a whole rather than a position within it. The title and detail the envelope carries"
            . "\nalongside are the ones the error catalogue lists for this code.",
            $markdown,
        );
    }

    /**
     * Test that a filterable column is tabled with capability and operators.
     *
     * @return void
     */
    public function testFilterableColumnIsTabledWithItsCapabilityAndOperators(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(
                property  : 'status',
                column    : 'status',
                capability: Capability::ENUM,
                operators : ['$eq', '$in', '$neq', '$null', '$notNull'],
            ),
        ])], [], []);

        self::assertStringContainsString(
            "| Field | Key | Filter | Operators | Order | Search |\n| --- | --- | --- | --- | --- | --- |\n",
            $markdown,
        );
        self::assertStringContainsString(
            '| `status` | `status` | `enum` | `$eq`, `$in`, `$neq`, `$null`, `$notNull` | - | - |',
            $markdown,
        );
    }

    /**
     * Test that each column is tabled with the registered operators its
     * capability admits, and with no filter once it admits none.
     *
     * @return void
     */
    public function testColumnsAreTabledWithTheRegisteredOperatorsTheirCapabilityAdmits(): void
    {
        $registry = app(OperatorRegistry::class);

        $registry->register('$starts', static function (): void {}, Capability::ENUM);

        foreach (['$eq', '$in', '$null', '$notNull'] as $token) {
            $registry->remove($token);
        }

        $surfaces = (new QuerySurfaceReader(app(SchemaIntrospectionProvider::class)))->read([User::class => UserResource::class], $registry);
        $markdown = $this->combinedGenerator()->generate($surfaces, [], []);

        self::assertStringContainsString('| `status` | `status` | `enum` | `$neq`, `$starts` | Index-backed | - |', $markdown);
        self::assertStringContainsString('| `email` | `email` | - | - | Index-backed | - |', $markdown);
    }

    /**
     * Test that a sortable aggregate and each column a sortable relation reads
     * are tabled as unindexed orders with the declared reason.
     *
     * @return void
     */
    public function testAggregateAndRelationOrderKeysAreTabledAsUnindexed(): void
    {
        $surfaces = (new QuerySurfaceReader(app(SchemaIntrospectionProvider::class)))->read([User::class => SortableUserResource::class], app(OperatorRegistry::class));
        $markdown = $this->combinedGenerator()->generate($surfaces, [], []);

        self::assertStringContainsString(
            "| `aggregates.posts_count` | `aggregates.posts_count` | - | - | Unindexed: Leaderboard over a few hundred authors | - |\n"
            . "| `aggregates.published_posts` | `aggregates.published_posts` | - | - | Unindexed: Leaderboard over a few hundred authors | - |\n"
            . "| `aggregates.article_views` | `aggregates.article_views` | - | - | Unindexed: Admin list of a few hundred authors | - |\n"
            . '| `latestArticle.views` | `latestArticle.views` | - | - | Unindexed: Admin list of a few hundred authors | - |',
            $markdown,
        );
    }

    /**
     * Test that a conditional filter and a conditional order are each marked in
     * their own cell, and a note says who may use them.
     *
     * @return void
     */
    public function testConditionalFilterAndOrderAreMarkedInTheirOwnCells(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(
                property         : 'email',
                column           : 'email',
                capability       : Capability::EXACT,
                operators        : ['$eq'],
                sortable         : true,
                filterConditional: true,
            ),
            new QueryColumnDescriptor(
                property       : 'salary',
                column         : 'salary',
                capability     : Capability::RANGE,
                operators      : ['$gt'],
                sortable       : true,
                unindexedReason: 'small',
                sortConditional: true,
            ),
        ])], [], []);

        self::assertStringContainsString('| `email` | `email` | `exact` (conditional) | `$eq` | Index-backed | - |', $markdown);
        self::assertStringContainsString('| `salary` | `salary` | `range` | `$gt` | Unindexed: small (conditional) | - |', $markdown);
        self::assertStringContainsString(
            "offset pagination.\n\nA filter or order marked conditional is open only to callers the resource shows the field to; any other "
            . 'caller is refused as for an undeclared key.',
            $markdown,
        );
    }

    /**
     * Test that an aliased column is tabled under property and column.
     *
     * @return void
     */
    public function testAliasedColumnIsTabledUnderBothNames(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(property: 'email', column: 'email_address', strategy: SearchStrategy::PREFIX),
        ])], [], []);

        self::assertStringContainsString('| `email` | `email_address` | - | - | - | `prefix` |', $markdown);
    }

    /**
     * Test that an indexed order is tabled as index-backed.
     *
     * @return void
     */
    public function testOrderAnIndexHoldsIsTabledAsIndexBacked(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(property: 'created_at', column: 'created_at', sortable: true),
        ])], [], []);

        self::assertStringContainsString('| `created_at` | `created_at` | - | - | Index-backed | - |', $markdown);
    }

    /**
     * Test that an exempted order is tabled as unindexed with escaped reason.
     *
     * @return void
     */
    public function testExemptedOrderIsTabledWithItsEscapedReason(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(
                property       : 'notes',
                column         : 'notes',
                sortable       : true,
                unindexedReason: "the table is small | and\nbounded",
            ),
        ])], [], []);

        self::assertStringContainsString('| Unindexed: the table is small \| and bounded | - |', $markdown);
    }

    /**
     * Test that a reason recorded against an unordered column is not shown.
     *
     * @return void
     */
    public function testRecordedReasonIsNotRenderedWithoutAnOrder(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [
            new QueryColumnDescriptor(
                property       : 'notes',
                column         : 'notes',
                capability     : Capability::OPAQUE,
                operators      : ['$eq'],
                unindexedReason: 'recorded against no order',
            ),
        ])], [], []);

        self::assertStringNotContainsString('recorded against no order', $markdown);
    }

    /**
     * Test that a resource answering no query says so plainly.
     *
     * @return void
     */
    public function testResourceAnsweringNothingSaysSoPlainly(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(OrganizationResource::class, [])], [], []);

        self::assertStringContainsString("\n\n## Organization\n", $markdown);
        self::assertStringContainsString("\nThis resource answers no filter, order, or search.\n", $markdown);
        self::assertStringNotContainsString('| Field | Key |', $markdown);
    }

    /**
     * Test that a resource's scopes are tabled with their arguments, required
     * ones marked, and the scope note is printed once any resource has one.
     *
     * @return void
     */
    public function testScopesAreTabledWithTheirArgumentsAndNoted(): void
    {
        $scopes = [
            new QueryScopeDescriptor('near', 'Within km | of the point.', ['lat' => true, 'km' => false]),
            new QueryScopeDescriptor('mine', conditional: true),
        ];

        $column   = new QueryColumnDescriptor(property: 'name', column: 'name', capability: Capability::EXACT, operators: ['$eq']);
        $markdown = $this->combinedGenerator()->generate([new QuerySurfaceDescriptor(UserResource::class, [$column], [], $scopes)], [], []);

        self::assertStringContainsString(
            "| --- | --- | --- | --- | --- | --- |\n| `name` | `name` | `exact` | `\$eq` | - | - |\n\n| Scope | Arguments | Description |\n| --- | --- | --- |\n"
            . "| `near` | `lat` (required), `km` | Within km \\| of the point. |\n| `mine` (conditional) | - | - |\n\nTraversable relations: none.\n",
            $markdown,
        );
        self::assertStringContainsString(
            "undeclared key.\n\nA scope is a predicate the server defines, invoked by name through `\$scope` in `filters`, alone or with "
            . "an object of the arguments its table lists; a scope marked conditional is open only to callers the resource allows.\n\n## Request Limits",
            $markdown,
        );
    }

    /**
     * Test that a resource answering scopes alone tables them without saying it
     * answers nothing, and no scope note is printed where none is declared.
     *
     * @return void
     */
    public function testAResourceAnsweringScopesAloneIsNotSaidToAnswerNothing(): void
    {
        $scoped = $this->combinedGenerator()->generate([new QuerySurfaceDescriptor(UserResource::class, [], [], [new QueryScopeDescriptor('upcoming')])], [], []);
        $plain  = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [])], [], []);

        self::assertStringContainsString("\n## User\n\n| Scope | Arguments | Description |\n", $scoped);
        self::assertStringNotContainsString('answers no filter', $scoped);
        self::assertStringNotContainsString('A scope is a predicate', $plain);
        self::assertStringNotContainsString('| Scope |', $plain);
    }

    /**
     * Test that traversable relations are named, or their absence stated.
     *
     * @return void
     */
    public function testTraversableRelationsAreNamedAndAbsenceIsStated(): void
    {
        $relations = [
            new QueryRelationDescriptor('author', PublicUserResource::class),
            new QueryRelationDescriptor('noteable', polymorphic: true),
            new QueryRelationDescriptor('tags'),
        ];

        $named = $this->combinedGenerator()->generate([new QuerySurfaceDescriptor(UserResource::class, [], $relations)], [], []);
        $none  = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [])], [], []);

        self::assertStringContainsString("\n\nTraversable relations: `author` (PublicUser), `noteable` (per type), `tags` (no nested filters).\n", $named);
        self::assertStringContainsString("\n\nTraversable relations: none.\n", $none);
    }

    /**
     * Test that a key carrying a backtick stays one code span in the table, a
     * scope and argument carrying a pipe keep it escaped in their row, and a
     * relation carrying a pipe is named without an escape in the prose.
     *
     * @return void
     */
    public function testDelimitedKeysRenderIntact(): void
    {
        $column   = new QueryColumnDescriptor(property: 'a`b', column: 'a`b', sortable: true);
        $scope    = new QueryScopeDescriptor('s|t', arguments: ['u|v' => true]);
        $markdown = $this->combinedGenerator()->generate([new QuerySurfaceDescriptor(UserResource::class, [$column], [new QueryRelationDescriptor('a|b')], [$scope])], [], []);

        self::assertStringContainsString("\n| ``a`b`` | ``a`b`` | - | - | Index-backed | - |\n", $markdown);
        self::assertStringContainsString("\n| `s\\|t` | `u\\|v` (required) | - |\n", $markdown);
        self::assertStringContainsString("\n\nTraversable relations: `a|b` (no nested filters).\n", $markdown);
    }

    /**
     * Test that a resource's own page size bounds are rendered after its column
     * table, and only for a resource that carries them.
     *
     * @return void
     */
    public function testOwnPageSizeIsRenderedOnlyForTheResourceCarryingIt(): void
    {
        $lowered   = $this->combinedGenerator()->generate([new QuerySurfaceDescriptor(UserResource::class, [], pageSize: new PageSize(25, 20))], [], []);
        $inherited = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [])], [], []);

        self::assertStringContainsString(
            "\nThis resource answers no filter, order, or search.\n\nPagination: at most 25 per page; default page size 20.\n\nTraversable relations: none.\n",
            $lowered,
        );
        self::assertStringNotContainsString('Pagination:', $inherited);
    }

    /**
     * Test that a flat reference renders one H2 per resource and no modules.
     *
     * @return void
     */
    public function testCombinedOutputUsesResourceLevelHeadingsOnly(): void
    {
        $markdown = $this->combinedGenerator()->generate([$this->surface(UserResource::class, [])], [], []);

        self::assertStringContainsString("\n\n## User\n", $markdown);
        self::assertStringNotContainsString('### ', $markdown);
    }

    /**
     * Test that resources are ordered by component name.
     *
     * @return void
     */
    public function testOrdersResourcesByComponentName(): void
    {
        $markdown = $this->combinedGenerator()->generate([
            $this->surface(UserResource::class, []),
            $this->surface(OrganizationResource::class, []),
        ], [], []);

        self::assertStringContainsString("\n\n## Organization\n", $markdown);
        self::assertStringContainsString("\n\n## User\n", $markdown);
        self::assertLessThan(strpos($markdown, '## User'), strpos($markdown, '## Organization'));
    }

    /**
     * Test that a modular reference renders shared first, then sorted modules.
     *
     * @return void
     */
    public function testGroupedOutputRendersCommonThenModuleHeadingsWithResourceSubsections(): void
    {
        $markdown = $this->groupedMarkdown();

        $common  = strpos($markdown, '## Common');
        $account = strpos($markdown, '## Account');
        $billing = strpos($markdown, '## Billing');

        self::assertIsInt($common);
        self::assertIsInt($account);
        self::assertIsInt($billing);
        self::assertStringContainsString('### Tag', $markdown);
        self::assertStringContainsString('### Organization', $markdown);
        self::assertLessThan($account, $common);
        self::assertLessThan($billing, $account);
    }

    /**
     * Test that a module gathers and orders all of its resources by name.
     *
     * @return void
     */
    public function testModuleGathersEveryResourceOrderedByComponentName(): void
    {
        $markdown = $this->groupedMarkdown();

        $post = strpos($markdown, '### Post');
        $user = strpos($markdown, '### User');

        self::assertIsInt($post);
        self::assertIsInt($user);
        self::assertLessThan($user, $post);
    }

    /**
     * Test that a reference without shared resources omits Common.
     *
     * @return void
     */
    public function testGroupedOutputOmitsCommonWhenNoSharedResources(): void
    {
        $markdown = $this->groupedGenerator()->generate([$this->surface(UserResource::class, [])], [], []);

        self::assertStringNotContainsString('## Common', $markdown);
        self::assertStringContainsString("\n\n## Account\n", $markdown);
        self::assertStringContainsString('### User', $markdown);
    }

    /**
     * Test that a reference without resources still renders the bounds.
     *
     * @return void
     */
    public function testEmptyReferenceStillRendersTheRequestBounds(): void
    {
        $markdown = $this->combinedGenerator()->generate([], ['max_nodes' => 100], []);

        self::assertStringContainsString('| `max_nodes` | 100 |', $markdown);
        self::assertStringNotContainsString('Traversable relations:', $markdown);
    }

    /**
     * Build a surface descriptor for the given resource and columns.
     *
     * @param  class-string  $resourceClass
     * @param  array<int, \SineMacula\ApiToolkit\OpenApi\Metadata\QueryColumnDescriptor>  $columns
     * @return \SineMacula\ApiToolkit\OpenApi\Metadata\QuerySurfaceDescriptor
     */
    private function surface(string $resourceClass, array $columns): QuerySurfaceDescriptor
    {
        return new QuerySurfaceDescriptor($resourceClass, $columns);
    }

    /**
     * Build a generator whose grouper resolves no module.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator
     */
    private function combinedGenerator(): QuerySurfaceDocGenerator
    {
        return new QuerySurfaceDocGenerator(new ModuleSectionGrouper(new MappedModuleResolver));
    }

    /**
     * Build a generator whose grouper maps the fixture resources to modules.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\QuerySurfaceDocGenerator
     */
    private function groupedGenerator(): QuerySurfaceDocGenerator
    {
        return new QuerySurfaceDocGenerator(new ModuleSectionGrouper(new MappedModuleResolver([
            UserResource::class         => new Module('App\Account', 'Account'),
            PostResource::class         => new Module('App\Account', 'Account'),
            OrganizationResource::class => new Module('App\Billing', 'Billing'),
        ])));
    }

    /**
     * Render the grouped reference from a deliberately unordered registration.
     *
     * @return string
     */
    private function groupedMarkdown(): string
    {
        return $this->groupedGenerator()->generate([
            $this->surface(OrganizationResource::class, []),
            $this->surface(UserResource::class, []),
            $this->surface(PostResource::class, []),
            $this->surface(TagResource::class, []),
        ], [], []);
    }
}
