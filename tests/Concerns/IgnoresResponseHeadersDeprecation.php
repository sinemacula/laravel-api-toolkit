<?php

declare(strict_types = 1);

namespace Tests\Concerns;

/**
 * TEMPORARY: swallows the deprecation symfony/http-foundation 8.2 raises each
 * time Laravel's Response sets its headers, which fails every test building a
 * response while deprecations become exceptions.
 *
 * Laravel has fixed this but not yet released the fix. Delete this trait and
 * every use of it once the required laravel/framework includes the fix.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
trait IgnoresResponseHeadersDeprecation
{
    /** @var string The deprecation Laravel's Response triggers on construction */
    private const string RESPONSE_HEADERS_DEPRECATION = 'Directly setting property "headers" of "Illuminate\Http\Response" is deprecated';

    /**
     * Swallow the Response headers deprecation and hand every other error to
     * the handler already registered.
     *
     * @return void
     */
    protected function setUpIgnoresResponseHeadersDeprecation(): void
    {
        $previous = null;

        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous): bool {
            if ($level === E_USER_DEPRECATED && str_contains($message, self::RESPONSE_HEADERS_DEPRECATION)) {
                return true;
            }

            return is_callable($previous) && $previous($level, $message, $file, $line) !== false;
        });
    }

    /**
     * Remove the handler, leaving the error handler stack as it was found.
     *
     * @return void
     */
    protected function tearDownIgnoresResponseHeadersDeprecation(): void
    {
        restore_error_handler();
    }
}
