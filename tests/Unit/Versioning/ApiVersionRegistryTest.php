<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\ApiVersionRegistry;
use Tests\Concerns\AssertsRefusedSettings;
use Tests\Fixtures\Versioning\AbstractFieldChange;
use Tests\Fixtures\Versioning\RemoveLegacyReports;
use Tests\Fixtures\Versioning\RenameUserFullName;
use Tests\Fixtures\Versioning\RenameUserName;
use Tests\TestCase;

/**
 * Tests for the registry of published API versions.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApiVersionRegistry::class)]
final class ApiVersionRegistryTest extends TestCase
{
    use AssertsRefusedSettings;

    /** @var string The full key the versions are listed under */
    private const string KEY = 'api-toolkit.versioning.versions';

    /** @var string A migration guide, its scheme in capitals */
    private const string GUIDE = 'HTTPS://example.com/migrating';

    /**
     * Provide registries the toolkit refuses, with the refusal naming the key.
     *
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refusedRegistryProvider(): iterable
    {
        yield 'a map, not a list' => [
            ['2026-01-01' => []],
            'The ' . self::KEY . ' setting must be a list of versions, oldest first; [array] given.',
        ];

        yield 'an entry that is not an array' => [
            ['2026-01-01'],
            'The ' . self::KEY . '.0 setting must be an array; [\'2026-01-01\'] given.',
        ];

        yield 'an unknown entry key' => [
            [['date' => '2026-01-01', 'deprecated' => '2027-01-01']],
            'The ' . self::KEY . '.0.deprecated setting is not a toolkit setting; remove it or correct its name.',
        ];

        yield 'a missing date' => [
            [['changes' => []]],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [null] given.',
        ];

        yield 'a date that is not a string' => [
            [['date' => 20260101]],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [20260101] given.',
        ];

        yield 'a malformed date' => [
            [['date' => '2026-1-01']],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [\'2026-1-01\'] given.',
        ];

        yield 'a date with a trailing newline' => [
            [['date' => "2026-01-01\n"]],
            'The ' . self::KEY . ".0.date setting must be a Y-m-d date; ['2026-01-01\n'] given.",
        ];

        yield 'a date with a leading digit' => [
            [['date' => '12026-01-01']],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [\'12026-01-01\'] given.',
        ];

        yield 'an impossible date' => [
            [['date' => '2026-02-30']],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [\'2026-02-30\'] given.',
        ];

        yield 'an impossible month' => [
            [['date' => '2026-13-01']],
            'The ' . self::KEY . '.0.date setting must be a Y-m-d date; [\'2026-13-01\'] given.',
        ];

        yield 'a date listed twice' => [
            [['date' => '2026-01-01'], ['date' => '2026-01-01']],
            'The ' . self::KEY . '.1.date setting must be a date after the 2026-01-01 listed before it; [\'2026-01-01\'] given.',
        ];

        yield 'dates out of order' => [
            [['date' => '2026-01-01'], ['date' => '2027-01-01'], ['date' => '2026-06-01']],
            'The ' . self::KEY . '.2.date setting must be a date after the 2027-01-01 listed before it; [\'2026-06-01\'] given.',
        ];

        yield 'changes on the oldest version' => [
            [['date' => '2026-01-01', 'changes' => [RenameUserName::class]]],
            'The ' . self::KEY . '.0.changes setting must be empty on the oldest version, as no older version would apply them; [array] given.',
        ];

        yield 'changes that are not a list' => [
            [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => RenameUserName::class]],
            'The ' . self::KEY . '.1.changes setting must be a list of VersionChange classes; [\'' . RenameUserName::class . '\'] given.',
        ];

        yield 'a change that is not a VersionChange' => [
            [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [RenameUserName::class, \stdClass::class]]],
            'The ' . self::KEY . '.1.changes.1 setting must be a concrete VersionChange class; [\'stdClass\'] given.',
        ];

        yield 'an abstract change' => [
            [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [AbstractFieldChange::class]]],
            'The ' . self::KEY . '.1.changes.0 setting must be a concrete VersionChange class; [\'' . AbstractFieldChange::class . '\'] given.',
        ];

        yield 'a change that is not a string' => [
            [['date' => '2026-01-01'], ['date' => '2027-01-01', 'changes' => [new RenameUserName]]],
            'The ' . self::KEY . '.1.changes.0 setting must be a concrete VersionChange class; [' . RenameUserName::class . '] given.',
        ];

        yield 'a change listed twice' => [
            [
                ['date' => '2026-01-01'],
                ['date' => '2027-01-01', 'changes' => [RenameUserName::class]],
                ['date' => '2028-01-01', 'changes' => [RemoveLegacyReports::class, RenameUserName::class]],
            ],
            'The ' . self::KEY . '.2.changes.1 setting must be a change not already listed at ' . self::KEY . '.1.changes.0; [\'' . RenameUserName::class . '\'] given.',
        ];

        yield 'a malformed deprecation date' => [
            [['date' => '2026-01-01', 'deprecated_at' => 'soon']],
            'The ' . self::KEY . '.0.deprecated_at setting must be a Y-m-d date; [\'soon\'] given.',
        ];

        yield 'a malformed sunset date' => [
            [['date' => '2026-01-01', 'sunset_at' => '2027-02-29']],
            'The ' . self::KEY . '.0.sunset_at setting must be a Y-m-d date; [\'2027-02-29\'] given.',
        ];

        yield 'a sunset before the deprecation' => [
            [['date' => '2026-01-01', 'deprecated_at' => '2027-01-02', 'sunset_at' => '2027-01-01']],
            'The ' . self::KEY . '.0.sunset_at setting must be a date on or after its deprecated_at of 2027-01-02; [\'2027-01-01\'] given.',
        ];

        yield 'a relative guide' => [
            [['date' => '2026-01-01', 'guide' => '/docs/migrating']],
            'The ' . self::KEY . '.0.guide setting must be an absolute http or https URL, or null; [\'/docs/migrating\'] given.',
        ];

        yield 'a guide of another scheme' => [
            [['date' => '2026-01-01', 'guide' => 'ftp://example.com/migrating']],
            'The ' . self::KEY . '.0.guide setting must be an absolute http or https URL, or null; [\'ftp://example.com/migrating\'] given.',
        ];

        yield 'a guide of a scheme ending in http' => [
            [['date' => '2026-01-01', 'guide' => 'xhttps://example.com/migrating']],
            'The ' . self::KEY . '.0.guide setting must be an absolute http or https URL, or null; [\'xhttps://example.com/migrating\'] given.',
        ];

        yield 'a guide that is not a URL' => [
            [['date' => '2026-01-01', 'guide' => 'https://']],
            'The ' . self::KEY . '.0.guide setting must be an absolute http or https URL, or null; [\'https://\'] given.',
        ];

        yield 'a guide that is not a string' => [
            [['date' => '2026-01-01', 'guide' => true]],
            'The ' . self::KEY . '.0.guide setting must be an absolute http or https URL, or null; [true] given.',
        ];

        yield 'a retired flag that is not a boolean' => [
            [['date' => '2026-01-01', 'retired' => 'yes']],
            'The ' . self::KEY . '.0.retired setting must be a boolean; [\'yes\'] given.',
        ];
    }

    /**
     * Test that a registry the toolkit refuses fails naming the exact key and
     * the reason.
     *
     * @param  array<array-key, mixed>  $versions
     * @param  string  $message
     * @return void
     */
    #[DataProvider('refusedRegistryProvider')]
    public function testRefusedRegistryFailsNamingTheKey(array $versions, string $message): void
    {
        $this->assertRefused(static fn (): ApiVersionRegistry => ApiVersionRegistry::from($versions), $message);
    }

    /**
     * Test that each version reads back with its changes and lifecycle, the
     * lifecycle defaulting to none.
     *
     * @return void
     */
    public function testVersionsReadBackWithTheirLifecycle(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01', 'changes' => [], 'deprecated_at' => '2027-01-01', 'sunset_at' => '2027-01-01', 'guide' => self::GUIDE, 'retired' => true],
            ['date' => '2027-03-01', 'changes' => [RenameUserName::class, RemoveLegacyReports::class]],
            ['date' => '2028-02-29', 'deprecated_at' => '2029-01-01'],
        ]);

        self::assertSame(['2026-01-01', [], '2027-01-01', '2027-01-01', self::GUIDE, true], $this->read($registry, '2026-01-01'));
        self::assertSame(['2027-03-01', [RenameUserName::class, RemoveLegacyReports::class], null, null, null, false], $this->read($registry, '2027-03-01'));
        self::assertSame(['2028-02-29', [], '2029-01-01', null, null, false], $this->read($registry, '2028-02-29'));
    }

    /**
     * Test that a date no version is published under is not found, and getting
     * it fails naming the date.
     *
     * @return void
     */
    public function testUnpublishedDateIsNotFound(): void
    {
        $registry = ApiVersionRegistry::from([['date' => '2026-01-01']]);

        self::assertNull($registry->find('2026-01-02'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No API version is published as [2026-01-02].');

        $registry->get('2026-01-02');
    }

    /**
     * Test that the changes through a version are those of it and every older
     * version, oldest first and in the order each version lists them.
     *
     * @return void
     */
    public function testChangesThroughAVersionIncludeEveryOlderOneInOrder(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01'],
            ['date' => '2027-01-01', 'changes' => [RenameUserName::class]],
            ['date' => '2028-01-01', 'changes' => [RemoveLegacyReports::class]],
        ]);

        self::assertSame([], $registry->changesThrough($registry->get('2026-01-01')));
        self::assertSame([RenameUserName::class], $registry->changesThrough($registry->get('2027-01-01')));
        self::assertSame([RenameUserName::class, RemoveLegacyReports::class], $registry->changesThrough($registry->get('2028-01-01')));
    }

    /**
     * Test that the changes after a version are those of every newer version, a
     * staged one included, oldest first and in the order each lists them.
     *
     * @return void
     */
    public function testChangesAfterAVersionIncludeEveryNewerOneInOrder(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01'],
            ['date' => '2027-01-01', 'changes' => [RenameUserName::class, RenameUserFullName::class]],
            ['date' => '2028-01-01', 'changes' => [RemoveLegacyReports::class]],
        ]);

        self::assertSame([RenameUserName::class, RenameUserFullName::class, RemoveLegacyReports::class], $registry->changesAfter($registry->get('2026-01-01')));
        self::assertSame([RemoveLegacyReports::class], $registry->changesAfter($registry->get('2027-01-01')));
        self::assertSame([], $registry->changesAfter($registry->get('2028-01-01')));
    }

    /**
     * Test that every version is listed oldest first, and the latest is the
     * newest not retired, staged or not, whatever the date.
     *
     * @return void
     */
    public function testLatestVersionIsTheNewestUnretiredOne(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01'],
            ['date' => '2026-06-01'],
            ['date' => '2027-01-01'],
            ['date' => '2028-01-01', 'retired' => true],
        ]);

        self::assertSame(['2026-01-01', '2026-06-01', '2027-01-01', '2028-01-01'], array_map(static fn (ApiVersion $version): string => $version->date, $registry->all()));

        foreach (['2025-06-01', '2028-06-01'] as $today) {
            Carbon::setTestNow(Carbon::parse($today, 'UTC'));

            self::assertSame('2027-01-01', $registry->latest()?->date);
        }
    }

    /**
     * Test that the versions not retired are listed oldest first, a retired one
     * between them passed over.
     *
     * @return void
     */
    public function testUnretiredVersionsAreListedOldestFirst(): void
    {
        $registry = ApiVersionRegistry::from([
            ['date' => '2026-01-01'],
            ['date' => '2026-06-01', 'retired' => true],
            ['date' => '2027-01-01'],
        ]);

        self::assertSame([$registry->get('2026-01-01'), $registry->get('2027-01-01')], $registry->unretired());
    }

    /**
     * Test that an empty registry publishes no version, and so none is latest.
     *
     * @return void
     */
    public function testEmptyRegistryPublishesNoVersion(): void
    {
        $registry = ApiVersionRegistry::from([]);

        self::assertNull($registry->find('2026-01-01'));
        self::assertSame([], $registry->all());
        self::assertSame([], $registry->unretired());
        self::assertNull($registry->latest());
    }

    /**
     * Read the date, changes and lifecycle of the version published under the
     * given date.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersionRegistry  $registry
     * @param  string  $date
     * @return array{string, list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>, string|null, string|null, string|null, bool}
     */
    private function read(ApiVersionRegistry $registry, string $date): array
    {
        $version = $registry->get($date);

        return [$version->date, $version->changes, $version->deprecatedAt, $version->sunsetAt, $version->guide, $version->retired];
    }
}
