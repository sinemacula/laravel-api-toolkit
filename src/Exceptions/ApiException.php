<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Exceptions;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Lang;
use SineMacula\ApiToolkit\Contracts\ErrorCodeInterface;
use SineMacula\Http\Enums\HttpStatus;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The base API exception, carrying its status and headers to any renderer.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
abstract class ApiException extends \Exception implements HttpExceptionInterface
{
    /** @var string The subject of a detail when the application name is not a string */
    private const string UNNAMED_APPLICATION = 'The application';

    /**
     * Constructor.
     *
     * @param  array<string, mixed>|null  $meta
     * @param  array<string, mixed>|null  $headers
     * @param  \Throwable|null  $previous
     * @param  string|null  $detail
     */
    public function __construct(

        /** Exception meta */
        private readonly ?array $meta = null,

        /** Exception headers */
        private readonly ?array $headers = null,

        // The previous throwable
        ?\Throwable $previous = null,

        /** The detail of this occurrence, in place of the catalogue's */
        private readonly ?string $detail = null,
    ) {
        parent::__construct($this->getCustomDetail(), $this->getStatusCode(), $previous);
    }

    /**
     * Get the detail the exception was raised with, else its code's catalogue
     * detail.
     *
     * @return string
     */
    public function getCustomDetail(): string
    {
        // Unset on an instance built without its constructor
        if (isset($this->detail) && $this->detail !== '') {
            return $this->detail;
        }

        $key = $this->getTranslationKey('detail');

        if (Lang::has($key)) {
            $translation = Lang::get($key, self::getDetailReplacements());

            return is_string($translation) ? $translation : '';
        }

        return '';
    }

    /**
     * Get the replacements every catalogue detail is translated with.
     *
     * @return array{app: string}
     */
    public static function getDetailReplacements(): array
    {
        $name = Config::get('app.name');

        return ['app' => is_string($name) ? $name : self::UNNAMED_APPLICATION];
    }

    /**
     * Get internal error code.
     *
     * @return int
     */
    public static function getInternalErrorCode(): int
    {
        return self::getInternalError()->getCode();
    }

    /**
     * Get HTTP status code.
     *
     * @return int
     *
     * @throws \LogicException
     */
    public static function getHttpStatusCode(): int
    {
        return self::getHttpStatus()?->getCode()
            ?? throw new \LogicException('The HTTP_STATUS constant must be defined on the exception');
    }

    /**
     * Get the HTTP status code for this exception instance.
     *
     * Overridden by subclasses carrying a runtime status, such as
     * HttpException.
     *
     * @return int
     */
    #[\Override]
    public function getStatusCode(): int
    {
        return static::getHttpStatusCode();
    }

    /**
     * Get the HTTP status for this exception instance.
     *
     * Null for a status with no enum case, such as the non-standard 419.
     *
     * @return \SineMacula\Http\Enums\HttpStatus|null
     */
    public function getStatus(): ?HttpStatus
    {
        return self::getHttpStatus();
    }

    /**
     * Get the custom title for the exception.
     *
     * @return string
     */
    public function getCustomTitle(): string
    {
        $key = $this->getTranslationKey('title');

        if (Lang::has($key)) {
            $translation = Lang::get($key);

            return is_string($translation) ? $translation : '';
        }

        return $this->getDefaultTitle();
    }

    /**
     * Get custom Meta.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomMeta(): ?array
    {
        return $this->meta;
    }

    /**
     * Get headers.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function getHeaders(): array
    {
        return (array) $this->headers;
    }

    /**
     * Get the namespace of the current exception.
     *
     * @return string
     */
    protected function getNamespace(): string
    {
        return 'api-toolkit';
    }

    /**
     * Derive a human-readable title from the HTTP status.
     *
     * Prefers the exceptions.http.{status} translation, then the enum case
     * name, then a generic literal.
     *
     * @return string
     */
    protected function getDefaultTitle(): string
    {
        $status = $this->getStatus();
        $key    = sprintf('%s::exceptions.http.%s', $this->getNamespace(), $status->value ?? 'unknown');

        if (Lang::has($key)) {
            $translation = Lang::get($key);

            return is_string($translation) ? $translation : '';
        }

        if ($status === null) {
            return 'Unknown Error';
        }

        return ucwords(strtolower(str_replace('_', ' ', $status->name)));
    }

    /**
     * Get internal error.
     *
     * @return \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface
     *
     * @throws \LogicException
     */
    private static function getInternalError(): ErrorCodeInterface
    {
        if (!defined(static::class . '::CODE')) {
            throw new \LogicException('The CODE constant must be defined on the exception');
        }

        /** @var \SineMacula\ApiToolkit\Contracts\ErrorCodeInterface */
        return constant(static::class . '::CODE');
    }

    /**
     * Get HTTP status, or null when no HTTP_STATUS constant is declared.
     *
     * @return \SineMacula\Http\Enums\HttpStatus|null
     */
    private static function getHttpStatus(): ?HttpStatus
    {
        if (!defined(static::class . '::HTTP_STATUS')) {
            return null;
        }

        /** @var \SineMacula\Http\Enums\HttpStatus */
        return constant(static::class . '::HTTP_STATUS');
    }

    /**
     * Return the translation key for the given key.
     *
     * @param  string  $key
     * @return string
     */
    private function getTranslationKey(string $key): string
    {
        return sprintf('%s::exceptions.%s.%s', $this->getNamespace(), static::getInternalErrorCode(), $key);
    }
}
