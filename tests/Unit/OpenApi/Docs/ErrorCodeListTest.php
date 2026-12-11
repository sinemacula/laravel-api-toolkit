<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Docs;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\Exceptions\ForbiddenException;
use SineMacula\ApiToolkit\Exceptions\MaintenanceModeException;
use SineMacula\ApiToolkit\Exceptions\NotAllowedException;
use SineMacula\ApiToolkit\Exceptions\NotFoundException;
use SineMacula\ApiToolkit\Exceptions\TooManyRequestsException;
use SineMacula\ApiToolkit\OpenApi\Builder\ErrorExampleBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Docs\ErrorCodeList;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ErrorCatalogueMismatchException;
use SineMacula\ApiToolkit\OpenApi\Metadata\ErrorDescriptor;
use SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Tests\Fixtures\Enums\AppErrorCode;
use Tests\Fixtures\Exceptions\WidgetFailureException;
use Tests\TestCase;

/**
 * Tests for the x-error-codes extension.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ErrorCodeList::class)]
final class ErrorCodeListTest extends TestCase
{
    /**
     * Test that the list holds each code an error response's envelope schema
     * references, directly or in a oneOf, and each a request can get before it
     * reaches an operation, once and ordered by code.
     *
     * @return void
     */
    public function testListsTheDocumentedAndGlobalCodesOnceEach(): void
    {
        self::assertSame([
            ['code' => 10001, 'name' => 'Unknown Error', 'description' => 'Something failed.', 'status' => 500],
            ['code' => 10103, 'name' => 'Not Found', 'description' => 'Nothing is there.', 'status' => 404],
            ['code' => 10104, 'name' => 'Method Not Allowed', 'description' => 'Not here.', 'status' => 405],
            ['code' => 10107, 'name' => 'Too Many Requests', 'description' => 'Slow down.', 'status' => 429],
            ['code' => 10200, 'name' => 'Maintenance Mode', 'description' => 'Back soon.', 'status' => 503],
            ['code' => 20001, 'name' => 'Error 20001', 'description' => 'The widget failed.', 'status' => 500],
        ], $this->errorCodes()->for(['paths' => self::paths()]));
    }

    /**
     * Test that a global code the handler renders as an uncatalogued exception
     * fails the list.
     *
     * @return void
     */
    public function testUncataloguedGlobalCodeFails(): void
    {
        config()->set('api-toolkit.exceptions.map', [MethodNotAllowedHttpException::class => ForbiddenException::class]);

        $this->expectException(ErrorCatalogueMismatchException::class);
        $this->expectExceptionMessage(sprintf(
            'The error code 10102 of [%s] is not in the error catalogue; add its namespace to api-toolkit.openapi.exception_namespaces.',
            ForbiddenException::class,
        ));

        $this->errorCodes()->for(['paths' => self::paths()]);
    }

    /**
     * Test that a document without paths lists no code, global ones included.
     *
     * @return void
     */
    public function testDocumentWithoutPathsListsNoCode(): void
    {
        self::assertSame([], $this->errorCodes()->for(['paths' => []]));
        self::assertSame([], $this->errorCodes()->for(['paths' => (object) []]));
        self::assertSame([], $this->errorCodes()->for([]));
    }

    /**
     * Test that a code takes the group its enum is mapped to, the toolkit's
     * codes, global ones included, through ErrorCode.
     *
     * @return void
     */
    public function testCodesTakeTheGroupTheirEnumIsMappedTo(): void
    {
        $this->configureGroups([ErrorCode::class => 'Platform', AppErrorCode::class => 'Billing']);

        $codes = $this->errorCodes()->for(['paths' => self::paths(), 'x-tagGroups' => self::tagGroups('Platform', 'Billing')]);

        self::assertSame(
            [10001 => 'Platform', 10103 => 'Platform', 10104 => 'Platform', 10107 => 'Platform', 10200 => 'Platform', 20001 => 'Billing'],
            array_column($codes, 'group', 'code'),
        );
        self::assertSame(['code' => 20001, 'name' => 'Error 20001', 'description' => 'The widget failed.', 'status' => 500, 'group' => 'Billing'], $codes[5]);
    }

    /**
     * Test that a code is ungrouped where the document's tag groups do not list
     * its group.
     *
     * @return void
     */
    public function testCodeIsUngroupedWhereTheDocumentLacksItsGroup(): void
    {
        $this->configureGroups([ErrorCode::class => 'Platform', AppErrorCode::class => 'Billing']);

        $partial = $this->errorCodes()->for(['paths' => self::paths(), 'x-tagGroups' => self::tagGroups('Platform')]);
        $none    = $this->errorCodes()->for(['paths' => self::paths()]);

        self::assertSame([10001 => 'Platform', 10103 => 'Platform', 10104 => 'Platform', 10107 => 'Platform', 10200 => 'Platform'], array_column($partial, 'group', 'code'));
        self::assertSame(['code' => 20001, 'name' => 'Error 20001', 'description' => 'The widget failed.', 'status' => 500], $partial[5]);
        self::assertSame([], array_column($none, 'group', 'code'));
    }

    /**
     * Test that a code whose enum is not mapped is ungrouped.
     *
     * @return void
     */
    public function testCodeOfAnUnmappedEnumIsUngrouped(): void
    {
        $this->configureGroups([ErrorCode::class => 'Platform']);

        $codes = $this->errorCodes()->for(['paths' => self::paths(), 'x-tagGroups' => self::tagGroups('Platform', 'Billing')]);

        self::assertSame([10001 => 'Platform', 10103 => 'Platform', 10104 => 'Platform', 10107 => 'Platform', 10200 => 'Platform'], array_column($codes, 'group', 'code'));
    }

    /**
     * Test that a numeric group name matches the name the document's tag groups
     * carry.
     *
     * @return void
     */
    public function testNumericGroupNameMatchesTheDocumentsGroup(): void
    {
        $this->configureGroups([AppErrorCode::class => '2024']);

        $codes = $this->errorCodes()->for(['paths' => self::paths(), 'x-tagGroups' => self::tagGroups('2024')]);

        self::assertSame([20001 => '2024'], array_column($codes, 'group', 'code'));
    }

    /**
     * Test that a code mapped to a group named "0" keeps it.
     *
     * @return void
     */
    public function testGroupNamedZeroIsKept(): void
    {
        $this->configureGroups([AppErrorCode::class => '0']);

        $codes = $this->errorCodes()->for(['paths' => self::paths(), 'x-tagGroups' => self::tagGroups('0')]);

        self::assertSame([20001 => '0'], array_column($codes, 'group', 'code'));
    }

    /**
     * Build the list, over the application's global middleware, from a
     * catalogue holding a code only a success response references, and none of
     * the code a default response references.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Docs\ErrorCodeList
     */
    private function errorCodes(): ErrorCodeList
    {
        $catalogue = self::createStub(MetadataCatalogue::class);

        $catalogue->method('getErrorCatalogue')->willReturn([
            new ErrorDescriptor(20001, 500, null, 'The widget failed.', WidgetFailureException::class),
            new ErrorDescriptor(10107, 429, 'Too Many Requests', 'Slow down.', TooManyRequestsException::class),
            new ErrorDescriptor(10108, 409, 'Conflict', 'It clashed.'),
            new ErrorDescriptor(10200, 503, 'Maintenance Mode', 'Back soon.', MaintenanceModeException::class),
            new ErrorDescriptor(10103, 404, 'Not Found', 'Nothing is there.', NotFoundException::class),
            new ErrorDescriptor(10104, 405, 'Method Not Allowed', 'Not here.', NotAllowedException::class),
            new ErrorDescriptor(10001, 500, 'Unknown Error', 'Something failed.'),
        ]);

        return new ErrorCodeList($catalogue, new ErrorExampleBuilder($catalogue), app(GlobalErrorResolver::class));
    }

    /**
     * Configure the tag groups and the groups of the error-code enums.
     *
     * @param  array<class-string, string>  $groups
     * @return void
     */
    private function configureGroups(array $groups): void
    {
        config()->set('api-toolkit.openapi.tag_groups', ['Platform' => ['Users'], 'Billing' => ['Invoices'], 2024 => ['Reports'], 0 => ['Ledger']]);
        config()->set('api-toolkit.openapi.error_code_groups', $groups);
    }

    /**
     * Build a document's tag groups of the given names.
     *
     * @param  string  ...$names
     * @return list<array{name: string, tags: list<string>}>
     */
    private static function tagGroups(string ...$names): array
    {
        return array_map(static fn (string $name): array => ['name' => $name, 'tags' => ['Users']], array_values($names));
    }

    /**
     * Build paths whose error responses reference envelopes under every kind of
     * status key, beside success responses referencing one.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function paths(): array
    {
        return [
            '/widgets' => [
                'parameters' => [['name' => 'page', 'in' => 'query']],
                'get'        => [
                    'responses' => [
                        200       => self::response(self::envelope(10108)),
                        '2XX'     => self::response(self::envelope(10108)),
                        429       => self::response(self::envelope(10107)),
                        '5XX'     => self::response(['oneOf' => [self::envelope(10001), self::envelope(20001)]]),
                        'default' => self::response(self::envelope(99999)),
                    ],
                ],
                'post' => [
                    'responses' => [
                        201   => ['description' => 'Created.'],
                        404   => self::response(self::envelope(10103)),
                        '4XX' => self::response(['oneOf' => [self::envelope(10107), ['$ref' => '#/components/schemas/Widget']]]),
                    ],
                ],
            ],
        ];
    }

    /**
     * Build a response whose JSON body takes the given schema, without the
     * examples the error responses usually carry.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function response(array $schema): array
    {
        return ['description' => 'Response.', 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /**
     * Build the reference to a code's envelope schema.
     *
     * @param  int  $code
     * @return array{'$ref': string}
     */
    private static function envelope(int $code): array
    {
        return ['$ref' => '#/components/schemas/Error' . $code];
    }
}
