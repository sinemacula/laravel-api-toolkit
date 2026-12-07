<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Docs\SchemaDescriptions;
use SineMacula\ApiToolkit\OpenApi\Exceptions\OrphanedDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes;
use Tests\Concerns\WritesDocsDirectories;
use Tests\TestCase;

/**
 * Tests for the resource schema descriptions.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(SchemaDescriptions::class)]
final class SchemaDescriptionsTest extends TestCase
{
    use WritesDocsDirectories;

    /** @var array<string, array<string, mixed>> The resource schemas described. */
    private const array SCHEMAS = [
        'User'         => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        'Organization' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
    ];

    /**
     * Test that a shared file leads its schema as the description, leaving the
     * other schemas unchanged.
     *
     * @return void
     */
    public function testSharedFileDescribesItsSchema(): void
    {
        $this->useDocsDirectory(['schemas/User.md' => "Accounts.\n"]);

        $expected = ['User' => ['description' => 'Accounts.', ...self::SCHEMAS['User']], 'Organization' => self::SCHEMAS['Organization']];

        self::assertSame($expected, $this->describe('public'));
        self::assertSame($expected, $this->describe('internal'));
    }

    /**
     * Test that an audience's file replaces the shared one for that audience
     * only.
     *
     * @return void
     */
    public function testAudienceFileReplacesTheSharedOne(): void
    {
        $this->useDocsDirectory([
            'schemas/User.md'                    => 'Accounts.',
            'audiences/internal/schemas/User.md' => 'Staff accounts.',
        ]);

        self::assertSame(['description' => 'Accounts.', ...self::SCHEMAS['User']], $this->describe('public')['User']);
        self::assertSame(['description' => 'Staff accounts.', ...self::SCHEMAS['User']], $this->describe('internal')['User']);
    }

    /**
     * Test that an empty audience file blanks the shared description for that
     * audience, the schemas after it still described.
     *
     * @return void
     */
    public function testEmptyAudienceFileBlanksTheSharedOne(): void
    {
        $this->useDocsDirectory([
            'schemas/User.md'                    => 'Accounts.',
            'schemas/Organization.md'            => 'Customers.',
            'audiences/internal/schemas/User.md' => '',
        ]);

        self::assertSame(
            ['User' => self::SCHEMAS['User'], 'Organization' => ['description' => 'Customers.', ...self::SCHEMAS['Organization']]],
            $this->describe('internal'),
        );
        self::assertSame(['description' => 'Accounts.', ...self::SCHEMAS['User']], $this->describe('public')['User']);
    }

    /**
     * Test that a shared file holding only whitespace adds no description.
     *
     * @return void
     */
    public function testEmptySharedFileAddsNothing(): void
    {
        $this->useDocsDirectory(['schemas/User.md' => " \n\n"]);

        self::assertSame(self::SCHEMAS, $this->describe('public'));
    }

    /**
     * Test that a file holding a zero is a description.
     *
     * @return void
     */
    public function testZeroIsADescription(): void
    {
        $this->useDocsDirectory(['schemas/User.md' => '0']);

        self::assertSame(['description' => '0', ...self::SCHEMAS['User']], $this->describe('public')['User']);
    }

    /**
     * Test that the schemas are unchanged without a docs directory, and with
     * one holding no schema files.
     *
     * @return void
     */
    public function testNoFileLeavesSchemasUnchanged(): void
    {
        config()->set('api-toolkit.openapi.docs_path', sys_get_temp_dir() . '/api-toolkit-absent-' . uniqid('', true));

        self::assertSame(self::SCHEMAS, $this->describe('public'));

        $this->useDocsDirectory(['tags/User.md' => 'Accounts.', 'operations/users.index.md' => 'Lists the users.']);

        self::assertSame(self::SCHEMAS, $this->describe('public'));
    }

    /**
     * Test that a schema name is matched against its escaped filename.
     *
     * @return void
     */
    public function testEscapedFilenameMatchesItsSchema(): void
    {
        $this->useDocsDirectory([
            'schemas/Admin%2FUser.md' => 'Administrators.',
            'schemas/%2EHidden.md'    => 'Hidden things.',
        ]);

        $schemas = ['Admin/User' => ['type' => 'object'], '.Hidden' => ['type' => 'object']];

        self::assertSame(
            ['Admin/User' => ['description' => 'Administrators.', 'type' => 'object'], '.Hidden' => ['description' => 'Hidden things.', 'type' => 'object']],
            (new SchemaDescriptions)->describe($schemas, 'public', self::routes()),
        );
    }

    /**
     * Test that a numeric schema name is described and keeps its key and place.
     *
     * @return void
     */
    public function testNumericSchemaNameKeepsItsKey(): void
    {
        $this->useDocsDirectory(['schemas/2024.md' => 'The vintage.']);

        $schemas = ['User' => ['type' => 'object'], 2024 => ['type' => 'object'], 'Organization' => ['type' => 'object']];

        self::assertSame(
            ['User' => ['type' => 'object'], 2024 => ['description' => 'The vintage.', 'type' => 'object'], 'Organization' => ['type' => 'object']],
            (new SchemaDescriptions)->describe($schemas, 'public', self::routes()),
        );
    }

    /**
     * Test that a shared file naming no resource schema fails.
     *
     * @return void
     */
    public function testFileNamingNoSchemaFails(): void
    {
        $dir = $this->useDocsDirectory(['schemas/UserStatus.md' => 'Statuses.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/schemas/UserStatus.md] matches no resource schema in any audience.', $dir),
            '/',
        ) . '$/');

        $this->describe('public');
    }

    /**
     * Test that an audience's file naming no resource schema fails, whichever
     * audience is described.
     *
     * @return void
     */
    public function testAudienceFileNamingNoSchemaFails(): void
    {
        $dir = $this->useDocsDirectory(['audiences/internal/schemas/Ghost.md' => 'Ghost.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/audiences/internal/schemas/Ghost.md] matches no resource schema in the [internal] audience.', $dir),
            '/',
        ) . '$/');

        $this->describe('public');
    }

    /**
     * Test that a file under the directory of an audience outside the export
     * fails.
     *
     * @return void
     */
    public function testFileUnderAnUnknownAudienceFails(): void
    {
        $dir = $this->useDocsDirectory(['audiences/partner/schemas/User.md' => 'Partner accounts.']);

        $this->expectException(OrphanedDocumentationException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(
            sprintf('The resource schema description [%s/audiences/partner/schemas/User.md] belongs to the [partner] audience, which is not configured.', $dir),
            '/',
        ) . '$/');

        $this->describe('public');
    }

    /**
     * Describe the resource schemas for the audience.
     *
     * @param  string  $audience
     * @return array<string, array<string, mixed>>
     */
    private function describe(string $audience): array
    {
        return (new SchemaDescriptions)->describe(self::SCHEMAS, $audience, self::routes());
    }

    /**
     * Build the routes of the public and internal audiences.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\DocumentedRoutes
     */
    private static function routes(): DocumentedRoutes
    {
        return new DocumentedRoutes(['public' => [], 'internal' => []], false);
    }
}
