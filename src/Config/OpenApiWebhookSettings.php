<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Config;

use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;

/**
 * The typed settings of the webhooks the OpenAPI export documents.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class OpenApiWebhookSettings
{
    /** @var string What a class listed twice accepts */
    private const string LISTED_CLASS = 'a class not already listed';

    /** @var string A header field name usable as a component key */
    private const string HEADER_NAME = '/^[A-Za-z0-9._-]+$/D';

    /** @var list<string> The lowercased headers OpenAPI ignores as header parameters */
    private const array IGNORED_HEADERS = ['accept', 'content-type', 'authorization'];

    /** @var string What the headers are keyed by */
    private const string HEADER_NAMES = 'a map keyed by header names of letters, digits, dots, underscores and hyphens, other than Accept, Content-Type and Authorization';

    /** @var string What a header accepts */
    private const string HEADER = 'an array of an optional non-empty string description and an optional array schema';

    /** @var string What the event property accepts */
    private const string EVENT_PROPERTY = 'a property other than %s, which takes the payload, or null';

    /** @var string A response key: a status, a status range or default */
    private const string RESPONSE_KEY = '/^(?:[1-5]XX|default)$/D';

    /** @var string What the responses accept */
    private const string RESPONSES = 'a non-empty map keyed by statuses, ranges such as 2XX, or default';

    /**
     * Return the classes declaring the documented webhooks, refusing a class
     * listed twice.
     *
     * @return list<string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function classes(): array
    {
        $classes = ToolkitConfig::readList('openapi.webhooks.classes');

        foreach ($classes as $index => $class) {
            if (array_search($class, $classes, true) !== $index) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.webhooks.classes.' . $index), self::LISTED_CLASS, $class);
            }
        }

        return $classes;
    }

    /**
     * Return the header parameters every webhook request carries, keyed by
     * name, each schema defaulting to a string.
     *
     * @return array<string, array{description: string|null, schema: array<array-key, mixed>}>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function headers(): array
    {
        $headers = [];

        foreach (ToolkitConfig::readMap('openapi.webhooks.headers') as $name => $header) {

            if (!is_string($name) || preg_match(self::HEADER_NAME, $name) !== 1 || in_array(strtolower($name), self::IGNORED_HEADERS, true)) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.webhooks.headers'), self::HEADER_NAMES, $name);
            }

            if (!self::isHeader($header)) {
                throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.webhooks.headers.' . $name), self::HEADER, $header);
            }

            $headers[$name] = ['description' => $header['description'] ?? null, 'schema' => $header['schema'] ?? ['type' => 'string']];
        }

        return $headers;
    }

    /**
     * Return the DefinesSchema class whose schema every webhook body fills, if
     * any; its contract is checked on export.
     *
     * @return string|null
     */
    public static function envelope(): ?string
    {
        return ToolkitConfig::readNullableString('openapi.webhooks.envelope');
    }

    /**
     * Return the envelope property each webhook's payload fills.
     *
     * @return string
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function payloadProperty(): string
    {
        return ToolkitConfig::readString('openapi.webhooks.payload_property');
    }

    /**
     * Return the envelope property pinned to each webhook's name, if any.
     *
     * @return string|null
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function eventProperty(): ?string
    {
        $property = ToolkitConfig::readNullableString('openapi.webhooks.event_property');
        $payload  = self::payloadProperty();

        if ($property === $payload) {
            throw InvalidConfigurationException::mustBe(ToolkitConfig::key('openapi.webhooks.event_property'), sprintf(self::EVENT_PROPERTY, $payload), $property);
        }

        return $property;
    }

    /**
     * Return the description of each response a receiver may answer with, keyed
     * by status, status range or default.
     *
     * @return non-empty-array<int|string, string>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function responses(): array
    {
        $key = ToolkitConfig::key('openapi.webhooks.responses');

        return self::checkedResponses(
            ToolkitConfig::readMap('openapi.webhooks.responses'),
            static fn (string $expectation, mixed $given, int|string|null $status): InvalidConfigurationException => InvalidConfigurationException::mustBe(
                $status === null ? $key : $key . '.' . $status,
                $expectation,
                $given,
            ),
        );
    }

    /**
     * Return the responses, throwing what the refusal makes of the expectation,
     * the value given and the status described, when they are empty, keyed by
     * anything but a status, a status range or default, or described by
     * anything but a non-empty string.
     *
     * @template T of \Throwable
     *
     * @param  array<array-key, mixed>  $responses
     * @param  \Closure(string, mixed, int|string|null): T  $refuse
     * @return non-empty-array<int|string, non-empty-string>
     *
     * @throws T
     */
    public static function checkedResponses(array $responses, \Closure $refuse): array
    {
        if ($responses === []) {
            throw $refuse(self::RESPONSES, $responses, null);
        }

        foreach ($responses as $status => $description) {

            if (is_int($status) ? $status < 100 || $status > 599 : preg_match(self::RESPONSE_KEY, $status) !== 1) {
                throw $refuse(self::RESPONSES, $status, null);
            }

            if (!is_string($description) || $description === '') {
                throw $refuse(ToolkitConfig::A_NON_EMPTY_STRING, $description, $status);
            }
        }

        /** @var non-empty-array<int|string, non-empty-string> */
        return $responses;
    }

    /**
     * Determine whether a header holds only an optional non-empty description
     * and an optional schema.
     *
     * @param  mixed  $header
     * @return bool
     *
     * @phpstan-assert-if-true array{description?: non-empty-string, schema?: array<array-key, mixed>} $header
     */
    private static function isHeader(mixed $header): bool
    {
        if (!is_array($header) || array_diff_key($header, ['description' => true, 'schema' => true]) !== []) {
            return false;
        }

        $described = !array_key_exists('description', $header) || (is_string($header['description']) && $header['description'] !== '');

        return $described && is_array($header['schema'] ?? []);
    }
}
