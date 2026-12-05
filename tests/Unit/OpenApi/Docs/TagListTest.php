<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Docs\TagList;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\TagConfigurationException;
use Tests\Concerns\BuildsDocumentedRoutes;
use Tests\Concerns\WritesDocsDirectories;
use Tests\TestCase;

/**
 * Tests for the top-level tag list.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(TagList::class)]
final class TagListTest extends TestCase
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
     * Test that the list is off with no order and no tag file.
     *
     * @return void
     */
    public function testListIsOffWithoutAnOrderOrATagFile(): void
    {
        $this->useDocsDirectory(['operations/users.index.md' => 'Lists the users.']);

        self::assertNull((new TagList)->for('public', self::taggedRoutes(['public' => ['User']])));
    }

    /**
     * Test that a tag file under another audience alone turns the list on.
     *
     * @return void
     */
    public function testTagFileUnderAnotherAudienceTurnsTheListOn(): void
    {
        $this->useDocsDirectory(['audiences/internal/tags/User.md' => 'Staff accounts.']);

        $routes = self::taggedRoutes(['public' => ['User', 'Article'], 'internal' => ['User']]);

        self::assertSame([['name' => 'Article'], ['name' => 'User']], (new TagList)->for('public', $routes));
        self::assertSame([['name' => 'User', 'description' => 'Staff accounts.']], (new TagList)->for('internal', $routes));
    }

    /**
     * Test that tag groups alone turn the list on.
     *
     * @return void
     */
    public function testGroupsAloneTurnTheListOn(): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Accounts' => ['User']]);

        self::assertSame([['name' => 'Article'], ['name' => 'User']], (new TagList)->for('public', self::taggedRoutes(['public' => ['User', 'Article']])));
    }

    /**
     * Test that tag extensions alone turn the list on.
     *
     * @return void
     */
    public function testExtensionsAloneTurnTheListOn(): void
    {
        config()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-displayName' => 'People']]);

        self::assertSame(
            [['name' => 'Article'], ['name' => 'User', 'x-displayName' => 'People']],
            (new TagList)->for('public', self::taggedRoutes(['public' => ['User', 'Article']])),
        );
    }

    /**
     * Test that a tag's extensions follow its name and description in their
     * configured order.
     *
     * @return void
     */
    public function testExtensionsFollowTheNameAndDescription(): void
    {
        $this->useDocsDirectory(['tags/User.md' => 'Accounts.']);

        config()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-order' => 2, 'x-meta' => ['icon' => 'person', 'tags' => []]]]);

        self::assertSame(
            [['name' => 'User', 'description' => 'Accounts.', 'x-order' => 2, 'x-meta' => ['icon' => 'person', 'tags' => []]]],
            (new TagList)->for('public', self::taggedRoutes(['public' => ['User']])),
        );
    }

    /**
     * Test that an extended tag another audience uses is left out of this one.
     *
     * @return void
     */
    public function testExtendedTagTheAudienceDoesNotUseIsLeftOut(): void
    {
        config()->set('api-toolkit.openapi.tag_extensions', ['Staff' => ['x-internal' => true]]);

        $routes = self::taggedRoutes(['public' => ['User'], 'internal' => ['Staff', 'User']]);

        self::assertSame([['name' => 'User']], (new TagList)->for('public', $routes));
        self::assertSame([['name' => 'Staff', 'x-internal' => true], ['name' => 'User']], (new TagList)->for('internal', $routes));
    }

    /**
     * Test that an extended tag no audience uses fails.
     *
     * @return void
     */
    public function testExtendedTagNoAudienceUsesFails(): void
    {
        config()->set('api-toolkit.openapi.tag_extensions', ['User' => ['x-a' => 1], 'Ghost' => ['x-a' => 1]]);

        $this->expectException(TagConfigurationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            'Unable to export the OpenAPI tags: api-toolkit.openapi.tag_extensions names [Ghost], which no audience uses.',
            '/',
        ) . '$/');

        (new TagList)->for('public', self::taggedRoutes(['public' => ['User'], 'internal' => ['Staff']]));
    }

    /**
     * Test that a numeric tag name takes the extensions keyed by it.
     *
     * @return void
     */
    public function testNumericTagNameTakesItsExtensions(): void
    {
        config()->set('api-toolkit.openapi.tag_extensions', [2024 => ['x-archived' => true]]);

        self::assertSame([['name' => '2024', 'x-archived' => true], ['name' => 'User']], (new TagList)->for('public', self::taggedRoutes(['public' => ['User', '2024']])));
    }

    /**
     * Provide tag orders that are not a list of distinct, non-empty names.
     *
     * @return iterable<string, array{mixed, class-string<\Throwable>, string}>
     */
    public static function malformedOrders(): iterable
    {
        yield 'null' => [null, InvalidConfigurationException::class, 'The api-toolkit.openapi.tags setting must be a list of non-empty strings; [null] given.'];
        yield 'not an array' => ['User', InvalidConfigurationException::class, 'The api-toolkit.openapi.tags setting must be a list of non-empty strings; [\'User\'] given.'];
        yield 'a map' => [['first' => 'User'], InvalidConfigurationException::class, 'The api-toolkit.openapi.tags setting must be a list of non-empty strings; [array] given.'];
        yield 'a non-string' => [['User', 7], InvalidConfigurationException::class, 'The api-toolkit.openapi.tags.1 setting must be a non-empty string; [7] given.'];
        yield 'an empty name' => [['User', ''], InvalidConfigurationException::class, 'The api-toolkit.openapi.tags.1 setting must be a non-empty string; [\'\'] given.'];
        yield 'a duplicate' => [
            ['User', 'Article', 'User'],
            TagConfigurationException::class,
            'Unable to export the OpenAPI tags: api-toolkit.openapi.tags must name each tag once.',
        ];
    }

    /**
     * Test that a malformed order fails even while the list is off.
     *
     * @param  mixed  $order
     * @param  class-string<\Throwable>  $exception
     * @param  string  $message
     * @return void
     */
    #[DataProvider('malformedOrders')]
    public function testMalformedOrderFailsEvenWhileTheListIsOff(mixed $order, string $exception, string $message): void
    {
        config()->set('api-toolkit.openapi.tags', $order);

        $this->expectException($exception);
        $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/');

        (new TagList)->for('public', self::taggedRoutes(['public' => ['User', 'Article', '7']]));
    }

    /**
     * Test that ordered tags lead and the rest follow naturally, ignoring case,
     * with exact ties broken byte-wise.
     *
     * @return void
     */
    public function testOrderedTagsLeadAndTheRestFollowNaturally(): void
    {
        config()->set('api-toolkit.openapi.tags', ['Widget', 'Account']);

        $routes = self::taggedRoutes(['public' => ['item10', 'Account', 'item2', 'apple', 'Widget', 'Item2'], 'internal' => ['Staff']]);

        self::assertSame(
            [['name' => 'Widget'], ['name' => 'Account'], ['name' => 'apple'], ['name' => 'Item2'], ['name' => 'item2'], ['name' => 'item10']],
            (new TagList)->for('public', $routes),
        );
    }

    /**
     * Test that ordering leads with the configured tags given, then the rest
     * naturally, keeping none it was not given.
     *
     * @return void
     */
    public function testOrderLeadsWithConfiguredTagsThenNatural(): void
    {
        config()->set('api-toolkit.openapi.tags', ['Widget', 'Ghost', 'Account']);

        self::assertSame(['Widget', 'Account', 'item2', 'item10'], (new TagList)->order([3 => 'item10', 5 => 'Account', 7 => 'item2', 9 => 'Widget']));
    }

    /**
     * Test that an ordered tag another audience uses is left out of this one.
     *
     * @return void
     */
    public function testTagUnusedByTheAudienceIsLeftOut(): void
    {
        config()->set('api-toolkit.openapi.tags', ['Staff', 'User']);

        $routes = self::taggedRoutes(['public' => ['User'], 'internal' => ['Staff', 'User']]);

        self::assertSame([['name' => 'User']], (new TagList)->for('public', $routes));
        self::assertSame([['name' => 'Staff'], ['name' => 'User']], (new TagList)->for('internal', $routes));
    }

    /**
     * Test that descriptions are attached and empty ones left out.
     *
     * @return void
     */
    public function testDescriptionsAreAttachedAndEmptyOnesLeftOut(): void
    {
        $this->useDocsDirectory([
            'tags/User.md'    => "Accounts.\n",
            'tags/Article.md' => " \n",
        ]);

        self::assertSame(
            [['name' => 'Article'], ['name' => 'User', 'description' => 'Accounts.'], ['name' => 'Widget']],
            (new TagList)->for('public', self::taggedRoutes(['public' => ['Widget', 'User', 'Article']])),
        );
    }

    /**
     * Test that an ordered tag no audience uses fails.
     *
     * @return void
     */
    public function testOrderedTagNoAudienceUsesFails(): void
    {
        config()->set('api-toolkit.openapi.tags', ['User', 'Ghost']);

        $this->expectException(TagConfigurationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            'Unable to export the OpenAPI tags: api-toolkit.openapi.tags names [Ghost], which no audience uses.',
            '/',
        ) . '$/');

        (new TagList)->for('public', self::taggedRoutes(['public' => ['User'], 'internal' => ['Staff']]));
    }

    /**
     * Test that a tag file matching no tag fails.
     *
     * @return void
     */
    public function testOrphanedTagFileFails(): void
    {
        $dir = $this->useDocsDirectory(['tags/Ghost.md' => 'Ghost.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(sprintf('The tag description [%s/tags/Ghost.md] matches no tag in any audience.', $dir), '/') . '$/');

        (new TagList)->for('public', self::taggedRoutes(['public' => ['User']]));
    }

    /**
     * Test that an audience using no tag gets no list.
     *
     * @return void
     */
    public function testAudienceUsingNoTagGetsNoList(): void
    {
        config()->set('api-toolkit.openapi.tags', ['User']);

        self::assertNull((new TagList)->for('partner', self::taggedRoutes(['public' => ['User'], 'partner' => []])));
    }
}
