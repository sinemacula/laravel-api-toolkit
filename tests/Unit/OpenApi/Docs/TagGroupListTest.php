<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Docs\TagGroupList;
use SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException;
use Tests\Concerns\BuildsDocumentedRoutes;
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
    use BuildsDocumentedRoutes;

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
