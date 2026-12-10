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

    /**
     * Test that the directive carries what it declares.
     *
     * @return void
     */
    public function testCarriesWhatItDeclares(): void
    {
        $webhook = new Webhook('invoice.payment_failed', UserResource::class, 'A payment failed', 'paymentFailed', '2026-06-01');

        self::assertSame('invoice.payment_failed', $webhook->name);
        self::assertSame(UserResource::class, $webhook->payload);
        self::assertSame('A payment failed', $webhook->summary);
        self::assertSame('paymentFailed', $webhook->id);
        self::assertSame('2026-06-01', $webhook->since);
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
     * Test that an empty summary, id or version is refused.
     *
     * @return void
     */
    public function testRefusesAnEmptySummaryIdOrVersion(): void
    {
        foreach (['summary', 'id', 'since'] as $field) {
            try {
                new Webhook('user.updated', UserResource::class, ...[$field => '']);

                self::fail(sprintf('An empty %s was accepted.', $field));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame(sprintf('A webhook %s must not be empty', $field), $exception->getMessage());
            }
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
