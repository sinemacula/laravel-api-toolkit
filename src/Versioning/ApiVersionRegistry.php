<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Versioning;

use SineMacula\ApiToolkit\Config\ToolkitConfig;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * The published API versions, oldest first.
 *
 * @phpstan-type Entry array{
 *     date: string,
 *     changes: list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>,
 *     deprecated_at: string|null,
 *     sunset_at: string|null,
 *     guide: string|null,
 *     retired: bool,
 * }
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ApiVersionRegistry
{
    /** @var string The setting the versions are listed under */
    private const string KEY = 'versioning.versions';

    /** @var list<string> The keys a version may declare */
    private const array ENTRY_KEYS = ['date', 'changes', 'deprecated_at', 'sunset_at', 'guide', 'retired'];

    /** @var string What a version date accepts */
    private const string A_DATE = 'a Y-m-d date';

    /** @var array<string, \SineMacula\ApiToolkit\Versioning\ApiVersion> The versions, oldest first, keyed by date */
    private array $versions;

    /**
     * Constructor.
     *
     * @param  list<Entry>  $entries
     */
    private function __construct(array $entries)
    {
        $versions = [];

        foreach ($entries as $entry) {
            $versions[$entry['date']] = new ApiVersion($entry['date'], $entry['changes'], $entry['deprecated_at'], $entry['sunset_at'], $entry['guide'], $entry['retired'], $this);
        }

        $this->versions = $versions;
    }

    /**
     * Build the registry from the configured versions, failing on the first
     * entry it refuses.
     *
     * @param  array<array-key, mixed>  $versions
     * @return self
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function from(array $versions): self
    {
        if (!array_is_list($versions)) {
            throw self::refused(self::KEY, 'a list of versions, oldest first', $versions);
        }

        $entries = [];

        foreach ($versions as $index => $version) {
            $entries[] = self::entry(self::KEY . '.' . $index, $version, $entries === [] ? null : end($entries)['date']);
        }

        self::assertChangesListedOnce($entries);

        return new self($entries);
    }

    /**
     * List every published version, oldest first.
     *
     * @return list<\SineMacula\ApiToolkit\Versioning\ApiVersion>
     */
    public function all(): array
    {
        return array_values($this->versions);
    }

    /**
     * List every version not retired, oldest first.
     *
     * @return list<\SineMacula\ApiToolkit\Versioning\ApiVersion>
     */
    public function unretired(): array
    {
        return array_values(array_filter($this->versions, static fn (ApiVersion $version): bool => !$version->retired));
    }

    /**
     * Return the newest version not retired, if any.
     *
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion|null
     */
    public function latest(): ?ApiVersion
    {
        $unretired = $this->unretired();

        return $unretired === [] ? null : end($unretired);
    }

    /**
     * Return the version published under the given date, if any.
     *
     * @param  string  $date
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion|null
     */
    public function find(string $date): ?ApiVersion
    {
        return $this->versions[$date] ?? null;
    }

    /**
     * Return the version published under the given date, failing when there is
     * none.
     *
     * @param  string  $date
     * @return \SineMacula\ApiToolkit\Versioning\ApiVersion
     *
     * @throws \InvalidArgumentException
     */
    public function get(string $date): ApiVersion
    {
        return $this->find($date)
            ?? throw new \InvalidArgumentException(sprintf('No API version is published as [%s].', $date));
    }

    /**
     * List the changes introduced by the given version and every older one,
     * oldest first.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion  $version
     * @return list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>
     */
    public function changesThrough(ApiVersion $version): array
    {
        $through = array_filter($this->versions, static fn (ApiVersion $published): bool => $published->date <= $version->date);

        return array_merge(...array_column($through, 'changes'));
    }

    /**
     * List the changes introduced by every version newer than the given one,
     * staged ones included, oldest first.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\ApiVersion  $version
     * @return list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>
     */
    public function changesAfter(ApiVersion $version): array
    {
        $after = array_filter($this->versions, static fn (ApiVersion $published): bool => $published->date > $version->date);

        return array_merge(...array_column($after, 'changes'));
    }

    /**
     * Check one configured version.
     *
     * @param  string  $key
     * @param  mixed  $version
     * @param  string|null  $previous
     * @return Entry
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function entry(string $key, mixed $version, ?string $previous): array
    {
        if (!is_array($version)) {
            throw self::refused($key, 'an array', $version);
        }

        $unknown = array_diff(array_keys($version), self::ENTRY_KEYS);

        if ($unknown !== []) {
            throw InvalidConfigurationException::unknown(ToolkitConfig::key($key . '.' . reset($unknown)));
        }

        $date = self::date($key . '.date', $version['date'] ?? null);

        if ($previous !== null && $date <= $previous) {
            throw self::refused($key . '.date', 'a date after the ' . $previous . ' listed before it', $date);
        }

        return [
            'date'    => $date,
            'changes' => self::changes($key . '.changes', $version['changes'] ?? [], $previous === null),
            ...self::lifecycle($key, $version),
        ];
    }

    /**
     * Check the lifecycle of one configured version.
     *
     * @param  string  $key
     * @param  array<array-key, mixed>  $version
     * @return array{deprecated_at: string|null, sunset_at: string|null, guide: string|null, retired: bool}
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function lifecycle(string $key, array $version): array
    {
        $deprecatedAt = self::nullableDate($key . '.deprecated_at', $version['deprecated_at'] ?? null);
        $sunsetAt     = self::nullableDate($key . '.sunset_at', $version['sunset_at'] ?? null);
        $guide        = $version['guide']   ?? null;
        $retired      = $version['retired'] ?? false;

        if ($deprecatedAt !== null && $sunsetAt !== null && $sunsetAt < $deprecatedAt) {
            throw self::refused($key . '.sunset_at', 'a date on or after its deprecated_at of ' . $deprecatedAt, $sunsetAt);
        }

        if ($guide !== null && (!is_string($guide) || preg_match('#^https?://#i', $guide) !== 1 || filter_var($guide, FILTER_VALIDATE_URL) === false)) {
            throw self::refused($key . '.guide', 'an absolute http or https URL, or null', $guide);
        }

        if (!is_bool($retired)) {
            throw self::refused($key . '.retired', 'a boolean', $retired);
        }

        return ['deprecated_at' => $deprecatedAt, 'sunset_at' => $sunsetAt, 'guide' => $guide, 'retired' => $retired];
    }

    /**
     * Check the changes one configured version introduces.
     *
     * @param  string  $key
     * @param  mixed  $changes
     * @param  bool  $oldest
     * @return list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function changes(string $key, mixed $changes, bool $oldest): array
    {
        if (!is_array($changes) || !array_is_list($changes)) {
            throw self::refused($key, 'a list of VersionChange classes', $changes);
        }

        if ($oldest && $changes !== []) {
            throw self::refused($key, 'empty on the oldest version, as no older version would apply them', $changes);
        }

        foreach ($changes as $index => $change) {
            if (!is_string($change) || !is_subclass_of($change, VersionChange::class) || (new \ReflectionClass($change))->isAbstract()) {
                throw self::refused($key . '.' . $index, 'a concrete VersionChange class', $change);
            }
        }

        /** @var list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>> */
        return $changes;
    }

    /**
     * Check that no change is listed twice across the versions.
     *
     * @param  list<array{changes: list<class-string<\SineMacula\ApiToolkit\Versioning\VersionChange>>}>  $entries
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function assertChangesListedOnce(array $entries): void
    {
        $listed = [];

        foreach ($entries as $index => $entry) {
            foreach ($entry['changes'] as $position => $change) {

                $key = sprintf('%s.%d.changes.%d', self::KEY, $index, $position);

                if (array_key_exists($change, $listed)) {
                    throw self::refused($key, 'a change not already listed at ' . ToolkitConfig::key($listed[$change]), $change);
                }

                $listed[$change] = $key;
            }
        }
    }

    /**
     * Check a date setting that may be null.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return string|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function nullableDate(string $key, mixed $value): ?string
    {
        return $value === null ? null : self::date($key, $value);
    }

    /**
     * Check a date setting.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function date(string $key, mixed $value): string
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw self::refused($key, self::A_DATE, $value);
        }

        return $value;
    }

    /**
     * Create the exception refusing the value of the given setting.
     *
     * @param  string  $key
     * @param  string  $expectation
     * @param  mixed  $value
     * @return \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    private static function refused(string $key, string $expectation, mixed $value): InvalidConfigurationException
    {
        return InvalidConfigurationException::mustBe(ToolkitConfig::key($key), $expectation, $value);
    }
}
