<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Attributes;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;
use Tests\Fixtures\OpenApi\Webhooks\TwiceExampledWebhook;

/**
 * Tests for the RequestExample attribute.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequestExample::class)]
final class RequestExampleTest extends TestCase
{
    /**
     * Test that the name and file are carried.
     *
     * @return void
     */
    public function testCarriesItsNameAndFile(): void
    {
        $example = new RequestExample('password', 'auth/sign-in/password.json');

        self::assertSame('password', $example->name);
        self::assertSame('auth/sign-in/password.json', $example->file);
    }

    /**
     * Test that an empty name is refused.
     *
     * @return void
     */
    public function testRefusesAnEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A request example must have a name');

        new RequestExample('', 'password.json');
    }

    /**
     * Test that a file outside the examples directory is refused.
     *
     * @return void
     */
    public function testRefusesAFileOutsideTheExamplesDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A request example file must be a relative path to a visible .json file inside the examples directory, [../password.json] given');

        new RequestExample('password', '../password.json');
    }

    /**
     * Test that the directive repeats on a method or a webhook's class, read
     * back in declaration order.
     *
     * @return void
     */
    public function testRepeatsOnAMethodOrClassInDeclarationOrder(): void
    {
        $attributes = (new \ReflectionMethod(PathDeclaredExampleController::class, 'signIn'))->getAttributes(RequestExample::class);
        $onClass    = (new \ReflectionClass(TwiceExampledWebhook::class))->getAttributes(RequestExample::class);
        $target     = (new \ReflectionClass(RequestExample::class))->getAttributes(\Attribute::class)[0]->newInstance();

        self::assertSame(['password', 'passkey'], array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->name, $attributes));
        self::assertSame(
            ['webhooks/user-created.json', 'webhooks/user-created-again.json'],
            array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->file, $onClass),
        );
        self::assertSame(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE, $target->flags);
    }
}
