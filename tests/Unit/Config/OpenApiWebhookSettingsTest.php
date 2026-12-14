<?php

declare(strict_types = 1);

namespace Tests\Unit\Config;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Config\OpenApiWebhookSettings;
use Tests\Concerns\ReadsSettings;
use Tests\Fixtures\OpenApi\Webhooks\SessionStartedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;
use Tests\TestCase;

/**
 * Tests for the typed settings of the documented webhooks.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(OpenApiWebhookSettings::class)]
final class OpenApiWebhookSettingsTest extends TestCase
{
    use ReadsSettings;

    /** @var string What the headers are keyed by */
    private const string HEADER_NAMES = 'a map keyed by header names of letters, digits, dots, underscores and hyphens, other than Accept, Content-Type and Authorization';

    /** @var string What a header accepts */
    private const string HEADER = 'an array of an optional non-empty string description and an optional array schema';

    /** @var string What the responses accept */
    private const string RESPONSES = 'a non-empty map keyed by statuses, ranges such as 2XX, or default';

    /**
     * Test that no webhook, header, envelope or event property is configured by
     * default, the payload fills data, and a receiver's acceptance is its one
     * response.
     *
     * @return void
     */
    public function testShipsNoWebhooksAndAnAcceptedResponse(): void
    {
        self::assertSame([], OpenApiWebhookSettings::classes());
        self::assertSame([], OpenApiWebhookSettings::headers());
        self::assertNull(OpenApiWebhookSettings::envelope());
        self::assertSame('data', OpenApiWebhookSettings::payloadProperty());
        self::assertNull(OpenApiWebhookSettings::eventProperty());
        self::assertSame(['2XX' => 'The receiver accepted the request.'], OpenApiWebhookSettings::responses());
    }

    /**
     * Test that the webhook classes are listed in their configured order.
     *
     * @return void
     */
    public function testListsTheWebhookClassesInOrder(): void
    {
        Config::set('api-toolkit.openapi.webhooks.classes', [SessionStartedWebhook::class, UserUpdatedWebhook::class]);

        self::assertSame([SessionStartedWebhook::class, UserUpdatedWebhook::class], OpenApiWebhookSettings::classes());
    }

    /**
     * Test that a configured responses map replaces the shipped one.
     *
     * @return void
     */
    public function testConfiguredResponsesReplaceTheShippedOnes(): void
    {
        Config::set('api-toolkit.openapi.webhooks.responses', ['default' => 'Any answer.']);

        self::assertSame(['default' => 'Any answer.'], OpenApiWebhookSettings::responses());
    }

    /**
     * Test that each header's schema defaults to a string and its description
     * to none.
     *
     * @return void
     */
    public function testHeaderSchemaDefaultsToAStringAndDescriptionToNone(): void
    {
        Config::set('api-toolkit.openapi.webhooks.headers', [
            'Webhook-Id'        => [],
            'Webhook-Timestamp' => ['schema' => ['type' => 'integer']],
            'X_Sig.v1'          => ['description' => 'The signature.'],
        ]);

        self::assertSame([
            'Webhook-Id'        => ['description' => null, 'schema' => ['type' => 'string']],
            'Webhook-Timestamp' => ['description' => null, 'schema' => ['type' => 'integer']],
            'X_Sig.v1'          => ['description' => 'The signature.', 'schema' => ['type' => 'string']],
        ], OpenApiWebhookSettings::headers());
    }

    /**
     * Provide the refused header names.
     *
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refusedHeaderNames(): iterable
    {
        yield 'integer' => [[5 => []], '5'];
        yield 'list' => [[[]], '0'];
        yield 'space' => [['Webhook Id' => []], '\'Webhook Id\''];
        yield 'colon' => [['Webhook:Id' => []], '\'Webhook:Id\''];
        yield 'accept' => [['accept' => []], '\'accept\''];
        yield 'content type' => [['Content-Type' => []], '\'Content-Type\''];
        yield 'authorization' => [['AUTHORIZATION' => []], '\'AUTHORIZATION\''];
    }

    /**
     * Test that a header named outside the grammar, or one OpenAPI ignores as a
     * header parameter, is refused.
     *
     * @param  array<array-key, mixed>  $headers
     * @param  string  $given
     * @return void
     */
    #[DataProvider('refusedHeaderNames')]
    public function testRefusesAHeaderName(array $headers, string $given): void
    {
        Config::set('api-toolkit.openapi.webhooks.headers', $headers);

        $this->assertRefused(OpenApiWebhookSettings::headers(...), sprintf('The api-toolkit.openapi.webhooks.headers setting must be %s; [%s] given.', self::HEADER_NAMES, $given));
    }

    /**
     * Provide the refused headers.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedHeaders(): iterable
    {
        yield 'string' => ['The id.', '\'The id.\''];
        yield 'unknown key' => [['required' => false], 'array'];
        yield 'empty description' => [['description' => ''], 'array'];
        yield 'null description' => [['description' => null], 'array'];
        yield 'string schema' => [['schema' => 'string'], 'array'];
    }

    /**
     * Test that a header holding anything but a non-empty description and a
     * schema array is refused.
     *
     * @param  mixed  $header
     * @param  string  $given
     * @return void
     */
    #[DataProvider('refusedHeaders')]
    public function testRefusesAHeader(mixed $header, string $given): void
    {
        Config::set('api-toolkit.openapi.webhooks.headers', ['Webhook-Id' => $header]);

        $this->assertRefused(
            OpenApiWebhookSettings::headers(...),
            sprintf('The api-toolkit.openapi.webhooks.headers.Webhook-Id setting must be %s; [%s] given.', self::HEADER, $given),
        );
    }

    /**
     * Test that the event property may not be the property the payload fills.
     *
     * @return void
     */
    public function testRefusesThePayloadPropertyAsTheEventProperty(): void
    {
        Config::set('api-toolkit.openapi.webhooks.event_property', 'data');

        $this->assertRefused(
            OpenApiWebhookSettings::eventProperty(...),
            'The api-toolkit.openapi.webhooks.event_property setting must be a property other than data, which takes the payload, or null; [\'data\'] given.',
        );

        Config::set('api-toolkit.openapi.webhooks.payload_property', 'payload');
        Config::set('api-toolkit.openapi.webhooks.event_property', 'payload');

        $this->assertRefused(
            OpenApiWebhookSettings::eventProperty(...),
            'The api-toolkit.openapi.webhooks.event_property setting must be a property other than payload, which takes the payload, or null; [\'payload\'] given.',
        );
    }

    /**
     * Test that data may be the event property once the payload fills another
     * property.
     *
     * @return void
     */
    public function testAcceptsDataAsTheEventPropertyWhenThePayloadFillsAnother(): void
    {
        Config::set('api-toolkit.openapi.webhooks.payload_property', 'payload');
        Config::set('api-toolkit.openapi.webhooks.event_property', 'data');

        self::assertSame('data', OpenApiWebhookSettings::eventProperty());
    }

    /**
     * Test that a response keyed by anything but a status, a range or default,
     * or described by anything but a non-empty string, is refused.
     *
     * @return void
     */
    public function testRefusesAResponseKeyOrDescription(): void
    {
        foreach ([[99, '99'], [600, '600'], ['2xx', '\'2xx\''], ['6XX', '\'6XX\''], ['Default', '\'Default\''], ['2XX ', '\'2XX \'']] as [$status, $given]) {

            Config::set('api-toolkit.openapi.webhooks.responses', [$status => 'Accepted.']);

            $this->assertRefused(
                OpenApiWebhookSettings::responses(...),
                sprintf('The api-toolkit.openapi.webhooks.responses setting must be %s; [%s] given.', self::RESPONSES, $given),
            );
        }

        foreach ([100, 599, '1XX', '5XX', 'default'] as $status) {

            Config::set('api-toolkit.openapi.webhooks.responses', [$status => 'Answered.']);

            self::assertSame([$status => 'Answered.'], OpenApiWebhookSettings::responses());
        }

        Config::set('api-toolkit.openapi.webhooks.responses', [202 => '']);

        $this->assertRefused(OpenApiWebhookSettings::responses(...), 'The api-toolkit.openapi.webhooks.responses.202 setting must be a non-empty string; [\'\'] given.');

        Config::set('api-toolkit.openapi.webhooks.responses', [202 => null]);

        $this->assertRefused(OpenApiWebhookSettings::responses(...), 'The api-toolkit.openapi.webhooks.responses.202 setting must be a non-empty string; [null] given.');
    }

    /**
     * Test that checked responses are refused by throwing what the given
     * refusal makes of the expectation, the value given and the status
     * described, and returned unchanged when they keep the rules.
     *
     * @return void
     */
    public function testCheckedResponsesRefusesThroughTheGivenFactory(): void
    {
        $cases = [
            [[], [self::RESPONSES, [], null]],
            [['2xx' => 'x'], [self::RESPONSES, '2xx', null]],
            [['2xx' => ''], [self::RESPONSES, '2xx', null]],
            [[202 => ''], ['a non-empty string', '', 202]],
            [['default' => null], ['a non-empty string', null, 'default']],
        ];

        foreach ($cases as [$responses, $arguments]) {

            $received = null;
            $refusal  = new \DomainException;

            try {
                OpenApiWebhookSettings::checkedResponses($responses, static function (mixed ...$given) use (&$received, $refusal): \DomainException {
                    $received = $given;

                    return $refusal;
                });

                self::fail('The responses were accepted.');
            } catch (\DomainException $exception) {
                self::assertSame($refusal, $exception);
            }

            self::assertSame($arguments, $received);
        }

        $responses = [200 => 'Received.', 'default' => 'Retried.'];

        self::assertSame($responses, OpenApiWebhookSettings::checkedResponses($responses, static fn (): \DomainException => new \DomainException));
    }

    /**
     * Return the settings class under test.
     *
     * @return class-string
     */
    #[\Override]
    protected static function settings(): string
    {
        return OpenApiWebhookSettings::class;
    }
}
