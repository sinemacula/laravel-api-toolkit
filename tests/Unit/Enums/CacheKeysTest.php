<?php

declare(strict_types = 1);

namespace Tests\Unit\Enums;

use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\ApiServiceProvider;
use SineMacula\ApiToolkit\Enums\CacheKeys;
use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * Tests for the CacheKeys enum.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(CacheKeys::class)]
final class CacheKeysTest extends TestCase
{
    /**
     * Provide all CacheKeys cases with their expected values.
     *
     * @return iterable<string, array{\SineMacula\ApiToolkit\Enums\CacheKeys, string}>
     */
    public static function caseProvider(): iterable
    {
        yield 'MODEL_SCHEMA_COLUMN_DEFINITIONS' => [CacheKeys::MODEL_SCHEMA_COLUMN_DEFINITIONS, 'model-schema-column-definitions:%s:%s:%s'];
        yield 'MODEL_SCHEMA_INDEXES' => [CacheKeys::MODEL_SCHEMA_INDEXES, 'model-schema-indexes:%s:%s:%s'];
        yield 'SEARCH_INDEX_PROOF' => [CacheKeys::SEARCH_INDEX_PROOF, 'search-index-proof:%s:%s'];
        yield 'METADATA_GENERATION' => [CacheKeys::METADATA_GENERATION, 'metadata-generation'];
        yield 'IDEMPOTENT_RESPONSE' => [CacheKeys::IDEMPOTENT_RESPONSE, 'idempotent-response:%s'];
        yield 'IDEMPOTENCY_LOCK' => [CacheKeys::IDEMPOTENCY_LOCK, 'idempotency-lock:%s'];
    }

    /**
     * Test that resolveKey returns a prefixed key with no replacements.
     *
     * @param  \SineMacula\ApiToolkit\Enums\CacheKeys  $case
     * @param  string  $expectedValue
     * @return void
     */
    #[DataProvider('caseProvider')]
    public function testResolveKeyWithEmptyReplacementsReturnsPrefixedKey(CacheKeys $case, string $expectedValue): void
    {
        Config::set('api-toolkit.cache.prefix', 'test-prefix');

        $result = $case->resolveKey();

        self::assertStringStartsWith('test-prefix:', $result);
        self::assertSame('test-prefix:' . $expectedValue, $result);
    }

    /**
     * Test that resolveKey uses the shipped prefix.
     *
     * @return void
     */
    public function testResolveKeyUsesTheShippedPrefix(): void
    {
        self::assertSame('api-toolkit:metadata-generation', CacheKeys::METADATA_GENERATION->resolveKey());
    }

    /**
     * Test that resolveKey fails when the prefix is missing, rather than
     * sharing another application's keys.
     *
     * @return void
     */
    public function testResolveKeyFailsWhenThePrefixIsMissing(): void
    {
        Config::set('api-toolkit.cache', []);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The api-toolkit.cache.prefix setting is missing; add it from the published config.');

        CacheKeys::METADATA_GENERATION->resolveKey();
    }

    /**
     * Test that resolveKey replaces multiple placeholders.
     *
     * @return void
     */
    public function testResolveKeyWithMultipleReplacements(): void
    {
        Config::set('api-toolkit.cache.prefix', 'app');

        $result = CacheKeys::SEARCH_INDEX_PROOF->resolveKey(['sqlite', 'users']);

        self::assertSame('app:search-index-proof:sqlite:users', $result);
    }

    /**
     * Test that each case has the expected backing value.
     *
     * @param  \SineMacula\ApiToolkit\Enums\CacheKeys  $case
     * @param  string  $expectedValue
     * @return void
     */
    #[DataProvider('caseProvider')]
    public function testCaseHasExpectedValue(CacheKeys $case, string $expectedValue): void
    {
        self::assertSame($expectedValue, $case->value);
    }

    /**
     * Test that the expected number of cases exist.
     *
     * @return void
     */
    public function testExpectedCaseCount(): void
    {
        self::assertCount(6, CacheKeys::cases());
    }

    /**
     * Get the package providers.
     *
     * @param  mixed  $app
     * @return array<int, class-string>
     */
    #[\Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [ApiServiceProvider::class];
    }
}
