<?php

declare(strict_types = 1);

namespace Tests\Unit\Exceptions;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Lang;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\Exceptions\ApiException;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;
use SineMacula\ApiToolkit\Exceptions\HttpException;
use SineMacula\ApiToolkit\Exceptions\MaintenanceModeException;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Enums\AppErrorCode;

/**
 * Tests for the ApiException abstract class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApiException::class)]
final class ApiExceptionTest extends TestCase
{
    /** @var string The catalogue detail of a bad request. */
    private const string BAD_REQUEST_DETAIL = 'There was an issue with the request, please try again';

    /**
     * Test that the constructor sets the code from the HTTP status.
     *
     * @return void
     */
    public function testConstructorSetsCodeFromHttpStatus(): void
    {
        $exception = new BadRequestException;

        self::assertSame(400, $exception->getCode());
    }

    /**
     * Test that the constructor sets the message to the translated detail.
     *
     * @return void
     */
    public function testConstructorSetsMessage(): void
    {
        self::assertSame('There was an issue with the request, please try again', (new BadRequestException)->getMessage());
    }

    /**
     * Test that getCustomDetail returns the translated detail.
     *
     * @return void
     */
    public function testGetCustomDetailReturnsTheTranslatedDetail(): void
    {
        self::assertSame('There was an issue with the request, please try again', (new BadRequestException)->getCustomDetail());
    }

    /**
     * Test that getCustomTitle returns the translated title.
     *
     * @return void
     */
    public function testGetCustomTitleReturnsTheTranslatedTitle(): void
    {
        self::assertSame('Bad Request', (new BadRequestException)->getCustomTitle());
    }

    /**
     * Test that getHttpStatusCode returns the correct HTTP code.
     *
     * @return void
     */
    public function testGetHttpStatusCodeReturnsCorrectCode(): void
    {
        self::assertSame(400, BadRequestException::getHttpStatusCode());
    }

    /**
     * Test that getInternalErrorCode returns the correct internal code.
     *
     * @return void
     */
    public function testGetInternalErrorCodeReturnsCorrectCode(): void
    {
        self::assertSame(10100, BadRequestException::getInternalErrorCode());
    }

    /**
     * Test that getCustomMeta returns meta when provided.
     *
     * @return void
     */
    public function testGetCustomMetaReturnsMetaWhenProvided(): void
    {
        $meta      = ['field' => 'The field is required.'];
        $exception = new BadRequestException($meta);

        self::assertSame($meta, $exception->getCustomMeta());
    }

    /**
     * Test that getCustomMeta returns null when no meta is provided.
     *
     * @return void
     */
    public function testGetCustomMetaReturnsNullWhenNotProvided(): void
    {
        $exception = new BadRequestException;

        self::assertNull($exception->getCustomMeta());
    }

    /**
     * Test that getHeaders returns headers when provided.
     *
     * @return void
     */
    public function testGetHeadersReturnsHeadersWhenProvided(): void
    {
        $headers   = ['X-Custom-Header' => 'value'];
        $exception = new BadRequestException(null, $headers);

        self::assertSame($headers, $exception->getHeaders());
    }

    /**
     * Test that getHeaders returns an empty array when no headers are provided.
     *
     * @return void
     */
    public function testGetHeadersReturnsEmptyArrayWhenNotProvided(): void
    {
        $exception = new BadRequestException;

        self::assertSame([], $exception->getHeaders());
    }

    /**
     * Test that getNamespace returns api-toolkit.
     *
     * @return void
     */
    public function testGetNamespaceReturnsApiToolkit(): void
    {
        $exception = new BadRequestException;

        $reflection = new \ReflectionMethod($exception, 'getNamespace');

        self::assertSame('api-toolkit', $reflection->invoke($exception));
    }

    /**
     * Test that the previous exception is passed through.
     *
     * @return void
     */
    public function testPreviousExceptionIsPassedThrough(): void
    {
        $previous  = new \RuntimeException('Original error');
        $exception = new BadRequestException(null, null, $previous);

        self::assertSame($previous, $exception->getPrevious());
    }

    /**
     * Test that a detail the exception is raised with replaces the catalogue
     * detail and the message.
     *
     * @return void
     */
    public function testRaisedDetailReplacesTheCatalogueDetailAndMessage(): void
    {
        $exception = new BadRequestException(detail: 'This email is already invited');

        self::assertSame('This email is already invited', $exception->getCustomDetail());
        self::assertSame('This email is already invited', $exception->getMessage());
    }

    /**
     * Provide raised details that fall back to the catalogue detail.
     *
     * @return iterable<string, array{string|null}>
     */
    public static function absentDetailProvider(): iterable
    {
        yield 'null' => [null];

        yield 'empty' => [''];
    }

    /**
     * Test that a null or empty raised detail falls back to the catalogue
     * detail.
     *
     * @param  string|null  $detail
     * @return void
     */
    #[DataProvider('absentDetailProvider')]
    public function testAbsentDetailFallsBackToTheCatalogueDetail(?string $detail): void
    {
        $exception = new BadRequestException(detail: $detail);

        self::assertSame(self::BAD_REQUEST_DETAIL, $exception->getCustomDetail());
        self::assertSame(self::BAD_REQUEST_DETAIL, $exception->getMessage());
    }

    /**
     * Test that an instance built without its constructor reads the catalogue
     * detail.
     *
     * @return void
     */
    public function testInstanceBuiltWithoutItsConstructorReadsTheCatalogueDetail(): void
    {
        $exception = (new \ReflectionClass(BadRequestException::class))->newInstanceWithoutConstructor();

        self::assertSame(self::BAD_REQUEST_DETAIL, $exception->getCustomDetail());
    }

    /**
     * Provide application names with the replacements each yields.
     *
     * @return iterable<string, array{mixed, array{app: string}}>
     */
    public static function detailReplacementsProvider(): iterable
    {
        yield 'string name' => ['Acme', ['app' => 'Acme']];
        yield 'missing name' => [null, ['app' => 'The application']];
        yield 'non-string name' => [['Acme'], ['app' => 'The application']];
    }

    /**
     * Test that the detail replacements name the application, or fall back to a
     * generic subject when the name is not a string.
     *
     * @param  mixed  $name
     * @param  array{app: string}  $replacements
     * @return void
     */
    #[DataProvider('detailReplacementsProvider')]
    public function testGetDetailReplacementsNamesTheApplication(mixed $name, array $replacements): void
    {
        Config::set('app.name', $name);

        self::assertSame($replacements, ApiException::getDetailReplacements());
    }

    /**
     * Test that the shipped maintenance detail holds the :app placeholder.
     *
     * @return void
     */
    public function testShippedMaintenanceDetailCarriesTheApplicationPlaceholder(): void
    {
        self::assertSame(
            ':app is currently in maintenance mode, please try again a little later',
            Lang::get('api-toolkit::exceptions.' . ErrorCode::MAINTENANCE_MODE->getCode() . '.detail'),
        );
    }

    /**
     * Provide application names with the maintenance detail each renders.
     *
     * @return iterable<string, array{string|null, string}>
     */
    public static function maintenanceDetailProvider(): iterable
    {
        yield 'string name' => ['Acme', 'Acme is currently in maintenance mode, please try again a little later'];
        yield 'missing name' => [null, 'The application is currently in maintenance mode, please try again a little later'];
    }

    /**
     * Test that a catalogue detail names the application in the detail and the
     * message.
     *
     * @param  string|null  $name
     * @param  string  $detail
     * @return void
     */
    #[DataProvider('maintenanceDetailProvider')]
    public function testCatalogueDetailNamesTheApplication(?string $name, string $detail): void
    {
        Config::set('app.name', $name);

        $exception = new MaintenanceModeException;

        self::assertSame($detail, $exception->getCustomDetail());
        self::assertSame($detail, $exception->getMessage());
    }

    /**
     * Test that an overridden detail can name the application.
     *
     * @return void
     */
    public function testDetailOverrideNamesTheApplication(): void
    {
        Config::set('app.name', 'Acme');
        Lang::addLines(['exceptions.' . ErrorCode::BAD_REQUEST->getCode() . '.detail' => ':app could not read the request'], 'en', 'api-toolkit');

        self::assertSame('Acme could not read the request', (new BadRequestException)->getCustomDetail());
    }

    /**
     * Test that a detail names the application as configured when it is read,
     * not when the translations were loaded.
     *
     * @return void
     */
    public function testDetailNamesTheApplicationAsConfiguredWhenRead(): void
    {
        Config::set('app.name', 'Acme');

        self::assertSame('Acme is currently in maintenance mode, please try again a little later', (new MaintenanceModeException)->getCustomDetail());

        Config::set('app.name', 'Beta');

        self::assertSame('Beta is currently in maintenance mode, please try again a little later', (new MaintenanceModeException)->getCustomDetail());
    }

    /**
     * Test that a detail the exception is raised with keeps its placeholder.
     *
     * @return void
     */
    public function testRaisedDetailKeepsItsPlaceholder(): void
    {
        Config::set('app.name', 'Acme');

        self::assertSame(':app is busy', (new BadRequestException(detail: ':app is busy'))->getCustomDetail());
    }

    /**
     * Test that getInternalErrorCode throws LogicException without the CODE
     * constant.
     *
     * @return void
     */
    public function testGetInternalErrorCodeWithoutCodeConstantThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The CODE constant must be defined on the exception');

        $class = new class extends ApiException {
            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::BAD_REQUEST;
        };

        $class::getInternalErrorCode();
    }

    /**
     * Test that getHttpStatusCode throws LogicException without the HTTP_STATUS
     * constant.
     *
     * @return void
     */
    public function testGetHttpStatusCodeWithoutHttpStatusConstantThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The HTTP_STATUS constant must be defined on the exception');

        $class = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::BAD_REQUEST;
        };

        $class::getHttpStatusCode();
    }

    /**
     * Test that a custom exception with proper constants works.
     *
     * @return void
     */
    public function testCustomExceptionWithConstantsWorks(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::NOT_FOUND;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::NOT_FOUND;
        };

        self::assertSame(10103, $exception::getInternalErrorCode());
        self::assertSame(404, $exception::getHttpStatusCode());
    }

    /**
     * Test that getStatusCode is publicly callable on instances.
     *
     * @return void
     */
    public function testGetStatusCodeIsPubliclyCallableOnInstances(): void
    {
        $exception = new BadRequestException;

        self::assertSame(400, $exception->getStatusCode());
    }

    /**
     * Test that getStatus is publicly callable on instances.
     *
     * @return void
     */
    public function testGetStatusIsPubliclyCallableOnInstances(): void
    {
        $exception = new BadRequestException;

        self::assertSame(HttpStatus::BAD_REQUEST, $exception->getStatus());
    }

    /**
     * Test that subclasses can override the translation namespace used to
     * resolve exception messages.
     *
     * @return void
     */
    public function testSubclassesCanOverrideTheTranslationNamespace(): void
    {
        // A missing key resolves to '', so only the override yields a detail
        Lang::addLines(['exceptions.10100.detail' => 'Custom namespace detail'], 'en', 'custom-namespace');

        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::BAD_REQUEST;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::BAD_REQUEST;

            /**
             * Get the namespace of the current exception.
             *
             * @return string
             */
            #[\Override]
            protected function getNamespace(): string
            {
                return 'custom-namespace';
            }
        };

        self::assertSame('Custom namespace detail', $exception->getCustomDetail());
    }

    /**
     * Test that getCustomDetail returns an empty string when the detail
     * translation key is missing from every locale.
     *
     * @return void
     */
    public function testGetCustomDetailReturnsEmptyStringWhenTranslationMissing(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::BAD_REQUEST;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::BAD_REQUEST;

            /**
             * Resolve from a namespace with no registered translations.
             *
             * @return string
             */
            #[\Override]
            protected function getNamespace(): string
            {
                return 'missing-namespace';
            }
        };

        self::assertSame('', $exception->getCustomDetail());
    }

    /**
     * Test that getNamespace is accessible to subclasses.
     *
     * @return void
     */
    public function testGetNamespaceIsAccessibleToSubclasses(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::BAD_REQUEST;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::BAD_REQUEST;

            /**
             * Expose the inherited namespace for assertion.
             *
             * @return string
             */
            public function exposedNamespace(): string
            {
                return $this->getNamespace();
            }
        };

        self::assertSame('api-toolkit', $exception->exposedNamespace());
    }

    /**
     * Test that getCustomTitle prefers a code-keyed title translation over the
     * status-derived default.
     *
     * @return void
     */
    public function testGetCustomTitleUsesCodeKeyedTranslationWhenPresent(): void
    {
        // Differs from the status-derived default title, "Bad Request"
        Lang::addLines(['exceptions.10100.title' => 'Bespoke Title'], 'en', 'code-keyed-title-ns');

        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::BAD_REQUEST;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::BAD_REQUEST;

            /**
             * Resolve translations from the custom namespace.
             *
             * @return string
             */
            #[\Override]
            protected function getNamespace(): string
            {
                return 'code-keyed-title-ns';
            }
        };

        self::assertSame('Bespoke Title', $exception->getCustomTitle());
    }

    /**
     * Test that an application exception declaring the generic HTTP error code
     * takes the code's title rather than its status title.
     *
     * @return void
     */
    public function testGetCustomTitleOfGenericHttpErrorCodeIsTheCodeTitle(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = ErrorCode::HTTP_ERROR;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::CONFLICT;
        };

        self::assertSame('HTTP Error', $exception->getCustomTitle());
    }

    /**
     * Test that getCustomTitle derives a multi-word title from the HTTP status
     * enum case name when no translation exists.
     *
     * @return void
     */
    public function testGetCustomTitleDerivesMultiWordTitleFromStatusName(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = AppErrorCode::WIDGET_FAILURE;

            /** The mapped HTTP status for the test exception. */
            public const HttpStatus HTTP_STATUS = HttpStatus::UNAVAILABLE_FOR_LEGAL_REASONS;
        };

        self::assertSame('Unavailable For Legal Reasons', $exception->getCustomTitle());
    }

    /**
     * Test that a published per-status translation localises the derived title
     * for the generic HTTP error path.
     *
     * @return void
     */
    public function testGetCustomTitleUsesPerStatusTranslationWhenPublished(): void
    {
        Lang::addLines(['exceptions.http.451' => 'Statutairement Indisponible'], 'en', 'api-toolkit');

        $exception = new HttpException(HttpStatus::UNAVAILABLE_FOR_LEGAL_REASONS);

        self::assertSame('Statutairement Indisponible', $exception->getCustomTitle());
    }

    /**
     * Test that an exception whose status has no enum case resolves its title
     * through the unknown-status translation key.
     *
     * @return void
     */
    public function testGetCustomTitleResolvesUnknownStatusThroughTranslationKey(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = AppErrorCode::WIDGET_FAILURE;

            /**
             * Get the HTTP status code for this exception instance.
             *
             * @return int
             */
            #[\Override]
            public function getStatusCode(): int
            {
                return 419;
            }

            /**
             * Get the HTTP status for this exception instance.
             *
             * @return \SineMacula\Http\Enums\HttpStatus|null
             */
            #[\Override]
            public function getStatus(): ?HttpStatus
            {
                return null;
            }
        };

        // The shipped lang file resolves the unknown-status key.
        self::assertSame('Unknown Error', $exception->getCustomTitle());

        Lang::addLines(['exceptions.http.unknown' => 'Erreur Inconnue'], 'en', 'api-toolkit');

        self::assertSame('Erreur Inconnue', $exception->getCustomTitle());
    }

    /**
     * Test that an exception whose status has no enum case falls back to the
     * generic literal title when no unknown-status translation is registered.
     *
     * @return void
     */
    public function testGetCustomTitleFallsBackToGenericLiteralWhenNoTranslationExists(): void
    {
        $exception = new class extends ApiException {
            /** The internal error code for the test exception. */
            public const ErrorCodeInterface CODE = AppErrorCode::WIDGET_FAILURE;

            /**
             * Get the HTTP status code for this exception instance.
             *
             * @return int
             */
            #[\Override]
            public function getStatusCode(): int
            {
                return 419;
            }

            /**
             * Get the HTTP status for this exception instance.
             *
             * @return \SineMacula\Http\Enums\HttpStatus|null
             */
            #[\Override]
            public function getStatus(): ?HttpStatus
            {
                return null;
            }

            /**
             * Resolve from a namespace with no registered translations.
             *
             * @return string
             */
            #[\Override]
            protected function getNamespace(): string
            {
                return 'missing-namespace-for-title';
            }
        };

        self::assertSame('Unknown Error', $exception->getCustomTitle());
    }

    /**
     * Test that a non-string per-status translation yields an empty title.
     *
     * @return void
     */
    public function testGetCustomTitleReturnsEmptyStringForNonStringStatusTranslation(): void
    {
        Lang::addLines(['exceptions.http.451' => ['nested' => 'value']], 'en', 'api-toolkit');

        $exception = new HttpException(HttpStatus::UNAVAILABLE_FOR_LEGAL_REASONS);

        self::assertSame('', $exception->getCustomTitle());
    }

    /**
     * Define the test environment.
     *
     * Loads the package's exception translations for getCustomDetail.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    protected function defineEnvironment(mixed $app): void
    {
        /** @var \Illuminate\Translation\Translator $translator */
        $translator = $app['translator'];

        $translator->addNamespace('api-toolkit', __DIR__ . '/../../../resources/lang');
    }
}
