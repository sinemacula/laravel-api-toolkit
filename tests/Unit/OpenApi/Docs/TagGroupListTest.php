<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Docs\TagGroupList;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException;
use Tests\Concerns\BuildsDocumentedRoutes;
use Tests\Concerns\WritesDocsDirectories;
use Tests\TestCase;

/**
 * Tests for the x-tagGroups extension.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TagGroupList::class)]
final class TagGroupListTest extends TestCase
{
    use BuildsDocumentedRoutes, WritesDocsDirectories;

    /**
     * Point the docs directory somewhere empty.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->useDocsDirectory();
    }

    /**
     * Test that nothing is exported while no group is configured.
     *
     * @return void
     */
    public function testNothingIsExportedWithoutGroups(): void
    {
        config()->set('api-toolkit.openapi.tags', ['User']);

        self::assertNull((new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User']])));
    }

    /**
     * Provide malformed group settings, with the message each fails with.
     *
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function malformedSettings(): iterable
    {
        yield 'groups that are not a map' => [
            'tag_groups',
            'Billing',
            'The api-toolkit.openapi.tag_groups setting must be an array; [\'Billing\'] given.',
        ];
        yield 'an empty default group name' => [
            'default_tag_group',
            '',
            'The api-toolkit.openapi.default_tag_group setting must be a non-empty string; [\'\'] given.',
        ];
    }

    /**
     * Test that malformed group settings fail even while grouping is off.
     *
     * @param  string  $setting
     * @param  mixed  $value
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedSettings')]
    public function testMalformedGroupsFailEvenWhileGroupingIsOff(string $setting, mixed $value, string $message): void
    {
        config()->set('api-toolkit.openapi.' . $setting, $value);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/');

        (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User']]));
    }

    /**
     * Provide groups refused on export, with the message each fails with.
     *
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refusedGroups(): iterable
    {
        yield 'a tag in two groups' => [
            ['Billing' => ['Order'], 'Accounts' => ['User', 'Order']],
            'The api-toolkit.openapi.tag_groups.Accounts.1 setting must be a tag not already listed by the Billing group; [\'Order\'] given.',
        ];
        yield 'a group named like the default' => [
            ['Other' => ['Order']],
            'The api-toolkit.openapi.default_tag_group setting must be a name no group in api-toolkit.openapi.tag_groups takes; [\'Other\'] given.',
        ];
    }

    /**
     * Test that the export refuses groups boot validation refuses.
     *
     * @param  array<array-key, mixed>  $groups
     * @param  string  $message
     * @return void
     */
    #[DataProvider('refusedGroups')]
    public function testRefusedGroupsFailTheExport(array $groups, string $message): void
    {
        config()->set('api-toolkit.openapi.tag_groups', $groups);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/');

        (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User', 'Order']]));
    }

    /**
     * Test that groups and their tags are exported in the configured order.
     *
     * @return void
     */
    public function testGroupsAreExportedInConfiguredOrder(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Catalogue' => ['Product', 'Category'], 'Billing' => ['Refund', 'Order']]);

        self::assertSame(
            [['name' => 'Catalogue', 'tags' => ['Product', 'Category']], ['name' => 'Billing', 'tags' => ['Refund', 'Order']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order', 'Category', 'Refund', 'Product']])),
        );
    }

    /**
     * Test that a grouped tag the audience does not use is left out.
     *
     * @return void
     */
    public function testTagsTheAudienceDoesNotUseAreLeftOut(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order', 'Refund']]);

        $routes = self::taggedRoutes(['public' => ['Order'], 'internal' => ['Order', 'Refund']]);

        self::assertSame([['name' => 'Billing', 'tags' => ['Order']]], (new TagGroupList)->for('public', $routes));
        self::assertSame([['name' => 'Billing', 'tags' => ['Order', 'Refund']]], (new TagGroupList)->for('internal', $routes));
    }

    /**
     * Test that a group holding no tag the audience uses is left out.
     *
     * @return void
     */
    public function testGroupLeftEmptyForTheAudienceIsLeftOut(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Staff' => ['Role'], 'Billing' => ['Order']]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order'], 'internal' => ['Role']])),
        );
    }

    /**
     * Test that the tags no group lists fall into a trailing group, in the tag
     * list's order.
     *
     * @return void
     */
    public function testUnlistedTagsFallIntoTheTrailingGroup(): void
    {
        config()->set('api-toolkit.openapi.tags', ['Widget']);
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'Other', 'tags' => ['Widget', 'apple', 'Item2', 'item2', 'item10']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['item10', 'Order', 'item2', 'apple', 'Widget', 'Item2']])),
        );
    }

    /**
     * Test that no trailing group is exported once every tag is grouped.
     *
     * @return void
     */
    public function testNoTrailingGroupWhenEveryTagIsGrouped(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order'], 'Accounts' => ['User']]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'Accounts', 'tags' => ['User']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User', 'Order']])),
        );
    }

    /**
     * Test that the configured default group name names the trailing group.
     *
     * @return void
     */
    public function testRenamedDefaultGroupNamesTheTrailingGroup(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);
        config()->set('api-toolkit.openapi.default_tag_group', 'General');

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'General', 'tags' => ['User']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User', 'Order']])),
        );
    }

    /**
     * Test that a tag differing from a grouped one only in case is not grouped
     * with it.
     *
     * @return void
     */
    public function testTagsDifferingOnlyInCaseStayDistinct(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'Other', 'tags' => ['order']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['order', 'Order']])),
        );
    }

    /**
     * Test that the groups and tags left after filtering are exported as lists.
     *
     * @return void
     */
    public function testSurvivingGroupsAndTagsAreReindexed(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Staff' => ['Role'], 'Billing' => ['Refund', 'Order', 'Invoice']]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order', 'Invoice']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order', 'Invoice'], 'internal' => ['Role', 'Refund']])),
        );
    }

    /**
     * Test that a numeric group name is exported as a string.
     *
     * @return void
     */
    public function testNumericGroupNameIsExportedAsAString(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['2024' => ['Order']]);

        self::assertSame([['name' => '2024', 'tags' => ['Order']]], (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order']])));
    }

    /**
     * Test that a grouped tag only another audience uses passes the check.
     *
     * @return void
     */
    public function testTagAnotherAudienceUsesPassesTheCheck(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Staff' => ['Role'], 'Billing' => ['Order']]);

        $routes = self::taggedRoutes(['public' => ['Order'], 'internal' => ['Order'], 'partner' => ['Role']]);

        self::assertSame([['name' => 'Billing', 'tags' => ['Order']]], (new TagGroupList)->for('public', $routes));
    }

    /**
     * Test that a grouped tag no audience uses fails the export.
     *
     * @return void
     */
    public function testGroupedTagNoAudienceUsesFailsTheExport(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Accounts' => ['User'], 'Billing' => ['Order', 'Refund', 'Invoice']]);

        $this->expectUnusedTag('Billing', 'Refund');

        (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['User', 'Order'], 'internal' => ['Invoice']]));
    }

    /**
     * Test that an audience using no tag still fails on a grouped tag no
     * audience uses.
     *
     * @return void
     */
    public function testAudienceWithoutTagsStillFailsOnAnUnusedGroupedTag(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Refund']]);

        $this->expectUnusedTag('Billing', 'Refund');

        (new TagGroupList)->for('partner', self::taggedRoutes(['public' => ['Order'], 'partner' => []]));
    }

    /**
     * Test that an audience using no tag gets no groups.
     *
     * @return void
     */
    public function testNothingIsExportedForAnAudienceWithoutTags(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        self::assertNull((new TagGroupList)->for('partner', self::taggedRoutes(['public' => ['Order'], 'partner' => []])));
    }

    /**
     * Test that a group's description is read from its file, and a group
     * without one is exported without a description.
     *
     * @return void
     */
    public function testGroupDescriptionIsReadFromItsFile(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order'], 'Catalogue' => ['Product']]);

        $this->useDocsDirectory(['tag-groups/Billing.md' => "Invoices and payments.\n"]);

        self::assertSame(
            [['name' => 'Billing', 'description' => 'Invoices and payments.', 'tags' => ['Order']], ['name' => 'Catalogue', 'tags' => ['Product']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order', 'Product']])),
        );
    }

    /**
     * Test that an audience's file replaces the shared description for that
     * audience, and an empty one blanks it.
     *
     * @return void
     */
    public function testAudienceFileReplacesTheSharedDescription(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        $this->useDocsDirectory([
            'tag-groups/Billing.md'                    => 'Invoices.',
            'audiences/internal/tag-groups/Billing.md' => 'Invoices and refunds.',
            'audiences/partner/tag-groups/Billing.md'  => '',
        ]);

        $routes = self::taggedRoutes(['public' => ['Order'], 'internal' => ['Order'], 'partner' => ['Order']]);

        self::assertSame([['name' => 'Billing', 'description' => 'Invoices.', 'tags' => ['Order']]], (new TagGroupList)->for('public', $routes));
        self::assertSame([['name' => 'Billing', 'description' => 'Invoices and refunds.', 'tags' => ['Order']]], (new TagGroupList)->for('internal', $routes));
        self::assertSame([['name' => 'Billing', 'tags' => ['Order']]], (new TagGroupList)->for('partner', $routes));
    }

    /**
     * Test that the trailing group is described by the file named after the
     * default group, renamed or not.
     *
     * @return void
     */
    public function testDefaultGroupIsDescribedByItsName(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        $routes = self::taggedRoutes(['public' => ['Order', 'User']]);

        $this->useDocsDirectory(['tag-groups/Other.md' => 'Everything else.']);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'Other', 'description' => 'Everything else.', 'tags' => ['User']]],
            (new TagGroupList)->for('public', $routes),
        );

        config()->set('api-toolkit.openapi.default_tag_group', 'Misc');

        $this->useDocsDirectory(['tag-groups/Misc.md' => 'Odds and ends.']);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']], ['name' => 'Misc', 'description' => 'Odds and ends.', 'tags' => ['User']]],
            (new TagGroupList)->for('public', $routes),
        );

        $dir = $this->useDocsDirectory(['tag-groups/Other.md' => 'Everything else.']);

        $this->expectOrphan(sprintf('The tag group description [%s/tag-groups/Other.md] matches no tag group in any audience.', $dir));

        (new TagGroupList)->for('public', $routes);
    }

    /**
     * Test that a group name is escaped into its filename as a tag name is.
     *
     * @return void
     */
    public function testEscapedGroupNameReadsItsEscapedFile(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing/Refunds' => ['Refund'], '2024' => ['Order']]);

        $this->useDocsDirectory(['tag-groups/Billing%2FRefunds.md' => 'Money back.', 'tag-groups/2024.md' => 'This year.']);

        self::assertSame(
            [['name' => 'Billing/Refunds', 'description' => 'Money back.', 'tags' => ['Refund']], ['name' => '2024', 'description' => 'This year.', 'tags' => ['Order']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order', 'Refund']])),
        );
    }

    /**
     * Provide files naming no configured group, relative to the docs directory,
     * with the message each fails with.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function orphanedFiles(): iterable
    {
        yield 'a shared file' => [
            'tag-groups/Ghost.md',
            'The tag group description [%s/tag-groups/Ghost.md] matches no tag group in any audience.',
        ];
        yield 'another audience\'s file' => [
            'audiences/internal/tag-groups/Ghost.md',
            'The tag group description [%s/audiences/internal/tag-groups/Ghost.md] matches no tag group in the [internal] audience.',
        ];
        yield 'a file of an audience that is not configured' => [
            'audiences/partner/tag-groups/Billing.md',
            'The tag group description [%s/audiences/partner/tag-groups/Billing.md] belongs to the [partner] audience, which is not configured.',
        ];
    }

    /**
     * Test that a file naming no configured group fails the export, whichever
     * audience's directory holds it.
     *
     * @param  string  $file
     * @param  string  $message
     * @return void
     */
    #[DataProvider('orphanedFiles')]
    public function testFileNamingNoConfiguredGroupFailsTheExport(string $file, string $message): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Billing' => ['Order']]);

        $dir = $this->useDocsDirectory([$file => 'Described.']);

        $this->expectOrphan(sprintf($message, $dir));

        (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order'], 'internal' => ['Order']]));
    }

    /**
     * Test that a group file fails the export while no group is configured, the
     * default group's included.
     *
     * @return void
     */
    public function testGroupFileFailsWhileNoGroupIsConfigured(): void
    {
        $dir = $this->useDocsDirectory(['tag-groups/Other.md' => 'Everything else.']);

        $this->expectOrphan(sprintf('The tag group description [%s/tag-groups/Other.md] matches no tag group in any audience.', $dir));

        (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order']]));
    }

    /**
     * Test that a file for a group an audience's document does not show is
     * accepted and unused, whether shared or the audience's own.
     *
     * @return void
     */
    public function testFileForAGroupTheAudienceDoesNotShowIsAccepted(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Staff' => ['Role'], 'Billing' => ['Order']]);

        $this->useDocsDirectory([
            'tag-groups/Staff.md'                     => 'Staff.',
            'tag-groups/Other.md'                     => 'Everything else.',
            'audiences/public/tag-groups/Staff.md'    => 'Staff.',
            'audiences/partner/tag-groups/Billing.md' => 'Invoices.',
        ]);

        self::assertSame(
            [['name' => 'Billing', 'tags' => ['Order']]],
            (new TagGroupList)->for('public', self::taggedRoutes(['public' => ['Order'], 'internal' => ['Role'], 'partner' => []])),
        );
    }

    /**
     * Expect the export to fail on a description file matching no group.
     *
     * @param  string  $message
     * @return void
     */
    private function expectOrphan(string $message): void
    {
        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/');
    }

    /**
     * Expect the export to fail on a grouped tag no audience uses.
     *
     * @param  string  $group
     * @param  string  $tag
     * @return void
     */
    private function expectUnusedTag(string $group, string $tag): void
    {
        $this->expectException(TagConfigurationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('Unable to export the OpenAPI tag groups: api-toolkit.openapi.tag_groups.%s names [%s], which no audience uses.', $group, $tag),
            '/',
        ) . '$/');
    }
}
