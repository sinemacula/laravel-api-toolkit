<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleSchemaToken;
use Tests\Fixtures\OpenApi\HttpsUrl;

/**
 * Tests for the token carrying the schema a rule object describes.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RuleSchemaToken::class)]
final class RuleSchemaTokenTest extends TestCase
{
    /**
     * Test that a token names the rule and carries its class and schema as
     * JSON.
     *
     * @return void
     */
    public function testTokenCarriesTheRuleAndSchemaAsJson(): void
    {
        self::assertSame(
            'rule-schema:{"rule":"App\\\Rule","schema":{"minimum":1.5,"maximum":2.0}}',
            (new RuleSchemaToken)->token('App\Rule', ['minimum' => 1.5, 'maximum' => 2.0]),
        );
    }

    /**
     * Test that a token's argument reads back as its rule and schema, values
     * keeping their type.
     *
     * @return void
     */
    public function testTokenReadsBackItsRuleAndSchema(): void
    {
        $schema = ['format' => 'uri', 'pattern' => '^a|b$', 'minLength' => 3, 'maximum' => 2.0, 'multipleOf' => 0.5, 'uniqueItems' => true];
        $token  = new RuleSchemaToken;

        self::assertSame(
            ['rule' => HttpsUrl::class, 'schema' => $schema],
            $token->read(substr($token->token(HttpsUrl::class, $schema), strlen(RuleSchemaToken::NAME) + 1)),
        );
    }

    /**
     * Provide values JSON cannot encode.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unencodableProvider(): iterable
    {
        yield 'invalid UTF-8' => ["\xff"];
        yield 'infinity' => [INF];
        yield 'not a number' => [NAN];
        yield 'list holding infinity' => [[1, -INF]];
    }

    /**
     * Test that a value JSON cannot encode is carried as null rather than
     * losing the token or reading back as another value.
     *
     * @param  mixed  $value
     * @return void
     */
    #[DataProvider('unencodableProvider')]
    public function testUnencodableValueIsCarriedAsNull(mixed $value): void
    {
        $token = new RuleSchemaToken;

        self::assertSame(
            ['rule' => HttpsUrl::class, 'schema' => ['minLength' => 1, 'maximum' => null]],
            $token->read(substr($token->token(HttpsUrl::class, ['minLength' => 1, 'maximum' => $value]), strlen(RuleSchemaToken::NAME) + 1)),
        );
    }

    /**
     * Provide arguments that do not hold a rule and schema.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'not json' => ['{"rule"'];
        yield 'scalar' => ['3'];
        yield 'missing rule' => ['{"schema":{}}'];
        yield 'non-string rule' => ['{"rule":3,"schema":{}}'];
        yield 'missing schema' => ['{"rule":"App\\\Rule"}'];
        yield 'non-object schema' => ['{"rule":"App\\\Rule","schema":"uri"}'];
    }

    /**
     * Test that an argument not holding a rule and schema reads as null.
     *
     * @param  string  $argument
     * @return void
     */
    #[DataProvider('invalidProvider')]
    public function testArgumentWithoutARuleAndSchemaReadsAsNull(string $argument): void
    {
        self::assertNull((new RuleSchemaToken)->read($argument));
    }
}
