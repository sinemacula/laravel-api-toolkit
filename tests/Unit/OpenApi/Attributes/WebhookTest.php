<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\Webhook;
use Tests\Fixtures\OpenApi\MfaChallengeShape;
use Tests\Fixtures\OpenApi\SignedInShape;
use Tests\Fixtures\Resources\UserResource;

/**
 * Tests for the webhook directive.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(Webhook::class)]
final class WebhookTest extends TestCase
{
    /** @var string The message refusing a name outside the grammar */
    private const string NAME_MESSAGE = 'A webhook name must start with a letter or digit, hold only letters, digits, dots, underscores and hyphens, be at most 255'
        . ' characters and not be only digits, [%s] given';

    /** @var string What the responses accept */
    private const string RESPONSES = 'a non-empty map keyed by statuses, ranges such as 2XX, or default';

    /**
     * Test that the directive carries what it declares, and no responses or
     * descriptions of its own unless it declares them.
     *
     * @return void
     */
    public function testCarriesWhatItDeclares(): void
    {
        $webhook = new Webhook(
            'invoice.payment_failed',
            UserResource::class,
            'A payment failed',
            'paymentFailed',
            '2026-06-01',
            ['2XX' => 'Received.', 'default' => 'Retried.'],
            'Sent when a payment fails.',
            'The invoice that failed.',
        );
        $undeclared = new Webhook('invoice.paid', UserResource::class);

        self::assertSame('invoice.payment_failed', $webhook->name);
        self::assertSame(UserResource::class, $webhook->payload);
        self::assertSame('A payment failed', $webhook->summary);
        self::assertSame('paymentFailed', $webhook->id);
        self::assertSame('2026-06-01', $webhook->since);
        self::assertSame(['2XX' => 'Received.', 'default' => 'Retried.'], $webhook->responses);
        self::assertSame('Sent when a payment fails.', $webhook->bodyDescription);
        self::assertSame('The invoice that failed.', $webhook->dataDescription);
        self::assertNull($undeclared->responses);
        self::assertNull($undeclared->bodyDescription);
        self::assertNull($undeclared->dataDescription);
    }

    /**
     * Test that names of letters, digits, dots, underscores and hyphens up to
     * 255 characters are accepted.
     *
     * @return void
     */
    public function testAcceptsNamesWithinTheGrammar(): void
    {
        foreach (['invoice.payment_failed', 'v2-user.updated', '3ds.challenge', str_repeat('a', 255)] as $name) {
            self::assertSame($name, (new Webhook($name, UserResource::class))->name);
        }
    }

    /**
     * Provide the names outside the grammar.
     *
     * @return iterable<string, array{string}>
     */
    public static function refusedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'path' => ['/users'];
        yield 'every operation' => ['*'];
        yield 'controller action' => ['App\Foo@bar'];
        yield 'leading backslash' => ['\x'];
        yield 'leading dot' => ['.hidden'];
        yield 'only digits' => ['404'];
        yield 'space' => ['user updated'];
        yield 'trailing newline' => ["user.updated\n"];
        yield 'too long' => [str_repeat('a', 256)];
    }

    /**
     * Test that a name that could read as a path, a handler, a list index or
     * every operation is refused.
     *
     * @param  string  $name
     * @return void
     */
    #[DataProvider('refusedNames')]
    public function testRefusesANameOutsideTheGrammar(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(self::NAME_MESSAGE, $name));

        new Webhook($name, UserResource::class);
    }

    /**
     * Test that a class, a list of classes and an inline schema are payloads,
     * and that only the first two name classes.
     *
     * @return void
     */
    public function testListsThePayloadClasses(): void
    {
        $schema = ['type' => 'object'];

        self::assertSame([UserResource::class], (new Webhook('user.updated', UserResource::class))->classes());
        self::assertSame([SignedInShape::class, MfaChallengeShape::class], (new Webhook('session.started', [SignedInShape::class, MfaChallengeShape::class]))->classes());
        self::assertNull((new Webhook('invoice.paid', $schema))->classes());
        self::assertSame($schema, (new Webhook('invoice.paid', $schema))->payload);
    }

    /**
     * Provide the payloads that are neither classes nor a schema.
     *
     * @return iterable<string, array{array<array-key, mixed>|string}>
     */
    public static function refusedPayloads(): iterable
    {
        yield 'empty class' => [''];
        yield 'empty list' => [[]];
        yield 'integer member' => [[1]];
        yield 'empty member' => [[UserResource::class, '']];
    }

    /**
     * Test that a payload naming nothing, or a list holding anything but class
     * names, is refused.
     *
     * @param  array<array-key, mixed>|string  $payload
     * @return void
     */
    #[DataProvider('refusedPayloads')]
    public function testRefusesAPayloadThatIsNeitherClassesNorASchema(array|string $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A webhook payload must name a class, a list of classes or an inline schema');

        new Webhook('user.updated', $payload);
    }

    /**
     * Test that an empty summary, id, version or description is refused.
     *
     * @return void
     */
    public function testRefusesAnEmptySummaryIdVersionOrDescription(): void
    {
        foreach (['summary', 'id', 'since', 'bodyDescription', 'dataDescription'] as $field) {
            try {
                new Webhook('user.updated', UserResource::class, ...[$field => '']);

                self::fail(sprintf('An empty %s was accepted.', $field));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame(sprintf('A webhook %s must not be empty', $field), $exception->getMessage());
            }
        }
    }

    /**
     * Test that responses keyed by a status from 100 to 599, a range or default
     * are accepted as given.
     *
     * @return void
     */
    public function testAcceptsResponsesWithinTheRules(): void
    {
        foreach ([100, 599, '1XX', '5XX', 'default'] as $status) {
            self::assertSame([$status => 'Answered.'], (new Webhook('user.updated', UserResource::class, responses: [$status => 'Answered.']))->responses);
        }
    }

    /**
     * Provide the responses outside the rules, with the message refusing each.
     *
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refusedResponses(): iterable
    {
        $responses   = 'The responses of webhook [user.updated] must be ' . self::RESPONSES . ', [%s] given';
        $description = 'The description of response [202] of webhook [user.updated] must be a non-empty string, [%s] given';

        yield 'empty' => [[], sprintf($responses, 'array')];
        yield 'status below 100' => [[99 => 'x'], sprintf($responses, '99')];
        yield 'status above 599' => [[600 => 'x'], sprintf($responses, '600')];
        yield 'lowercase range' => [['2xx' => 'x'], sprintf($responses, '\'2xx\'')];
        yield 'range above 5XX' => [['6XX' => 'x'], sprintf($responses, '\'6XX\'')];
        yield 'capitalised default' => [['Default' => 'x'], sprintf($responses, '\'Default\'')];
        yield 'trailing space' => [['2XX ' => 'x'], sprintf($responses, '\'2XX \'')];
        yield 'empty description' => [[202 => ''], sprintf($description, '\'\'')];
        yield 'null description' => [[202 => null], sprintf($description, 'null')];
        yield 'integer description' => [[202 => 5], sprintf($description, '5')];
        yield 'range description' => [['4XX' => ''], 'The description of response [4XX] of webhook [user.updated] must be a non-empty string, [\'\'] given'];
        yield 'bad key before its description' => [['2xx' => ''], sprintf($responses, '\'2xx\'')];
    }

    /**
     * Test that responses breaking the configured map's rules are refused,
     * naming the webhook and the value given.
     *
     * @param  array<array-key, mixed>  $responses
     * @param  string  $message
     * @return void
     */
    #[DataProvider('refusedResponses')]
    public function testRefusesResponsesOutsideTheRules(array $responses, string $message): void
    {
        try {
            new Webhook('user.updated', UserResource::class, responses: $responses);

            self::fail('The responses were accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
    }

    /**
     * Test that the directive targets a class once.
     *
     * @return void
     */
    public function testTargetsAClassOnce(): void
    {
        $target = (new \ReflectionClass(Webhook::class))->getAttributes(\Attribute::class)[0]->newInstance();

        self::assertSame(\Attribute::TARGET_CLASS, $target->flags);
    }
}
