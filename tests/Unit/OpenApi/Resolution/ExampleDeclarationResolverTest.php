<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\OpenApi\Attributes\ErrorExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ExampleDeclarationResolver;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Enums\AppErrorCode;
use Tests\Fixtures\OpenApi\PathDeclaredExampleController;
use Tests\Fixtures\OpenApi\PathParameterExampleController;
use Tests\Fixtures\OpenApi\PathResponseExampleController;
use Tests\Fixtures\OpenApi\Webhooks\TwiceExampledWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserCreatedWebhook;
use Tests\Fixtures\OpenApi\Webhooks\UserUpdatedWebhook;

/**
 * Tests for the example declaration resolver.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ExampleDeclarationResolver::class)]
final class ExampleDeclarationResolverTest extends TestCase
{
    /**
     * Test that each kind of example is resolved in declaration order.
     *
     * @return void
     */
    public function testResolvesEachKindInDeclarationOrder(): void
    {
        $resolver = new ExampleDeclarationResolver;

        self::assertEquals(
            [
                new RequestExample('password', 'auth/sign-in-password.json'),
                new RequestExample('passkey', 'auth/sign-in-passkey.json'),
            ],
            $resolver->requests(PathDeclaredExampleController::class, 'signIn'),
        );
        self::assertEquals(
            [
                new ResponseExample(HttpStatus::OK, 'pending', 'auth/pending.json'),
                new ResponseExample(HttpStatus::OK, 'signed-in', 'auth/signed-in.json'),
            ],
            $resolver->responses(PathResponseExampleController::class, 'challenge'),
        );
        self::assertEquals(
            [new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')],
            $resolver->errors(PathDeclaredExampleController::class, 'signIn'),
        );
    }

    /**
     * Test that one code may carry several error examples, and one name serve
     * two statuses, each resolved in declaration order.
     *
     * @return void
     */
    public function testResolvesSeveralErrorExamplesOfACodeAndANameOnTwoStatuses(): void
    {
        self::assertEquals(
            [
                new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json'),
                new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, AppErrorCode::WIDGET_FAILURE, 'widget-failed', 'auth/widget-422.json'),
                new ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'wrong-password', 'auth/wrong-password-422.json'),
                new ErrorExample(HttpStatus::BAD_REQUEST, ErrorCode::BAD_REQUEST, 'email-taken', 'auth/sign-in-400.json'),
            ],
            (new ExampleDeclarationResolver)->errors(PathDeclaredExampleController::class, 'everyRejection'),
        );
    }

    /**
     * Test that the path parameter examples are resolved by name, and that an
     * action declaring none resolves none.
     *
     * @return void
     */
    public function testResolvesPathParameterExamplesByName(): void
    {
        $resolver = new ExampleDeclarationResolver;

        self::assertSame(['document' => 'annual-report', 'page' => 2], $resolver->pathParameters(PathParameterExampleController::class, 'page'));
        self::assertSame([], $resolver->pathParameters(PathResponseExampleController::class, 'bare'));
    }

    /**
     * Test that the files of every kind are listed, requests first, then
     * responses, then errors.
     *
     * @return void
     */
    public function testFilesListsEveryKind(): void
    {
        self::assertSame(
            ['auth/sign-in-password.json', 'auth/signed-in.json', 'auth/sign-in-422.json'],
            (new ExampleDeclarationResolver)->files(PathDeclaredExampleController::class, 'remember'),
        );
    }

    /**
     * Test that an action, closure or missing method declaring nothing resolves
     * no example.
     *
     * @return void
     */
    public function testUndeclaredActionResolvesNone(): void
    {
        $resolver = new ExampleDeclarationResolver;

        self::assertSame([], $resolver->files(PathResponseExampleController::class, 'bare'));
        self::assertSame([], $resolver->files(null, 'signIn'));
        self::assertSame([], $resolver->files(PathResponseExampleController::class, 'missing'));
    }

    /**
     * Test that a request example name declared twice fails.
     *
     * @return void
     */
    public function testRequestNameDeclaredTwiceFails(): void
    {
        $this->expectDuplicate(sprintf('The request example [password] is declared more than once on %s::duplicatedRequest.', PathDeclaredExampleController::class));

        (new ExampleDeclarationResolver)->requests(PathDeclaredExampleController::class, 'duplicatedRequest');
    }

    /**
     * Test that a response example name declared twice fails.
     *
     * @return void
     */
    public function testResponseNameDeclaredTwiceFails(): void
    {
        $this->expectDuplicate(sprintf('The response example [signed-in] is declared more than once on %s::duplicated.', PathResponseExampleController::class));

        (new ExampleDeclarationResolver)->responses(PathResponseExampleController::class, 'duplicated');
    }

    /**
     * Test that an error example name declared twice for a status fails.
     *
     * @return void
     */
    public function testErrorNameDeclaredTwiceForAStatusFails(): void
    {
        $this->expectDuplicate(sprintf(
            'The error example [email-taken] for status 422 is declared more than once on %s::duplicatedError.',
            PathDeclaredExampleController::class,
        ));

        (new ExampleDeclarationResolver)->errors(PathDeclaredExampleController::class, 'duplicatedError');
    }

    /**
     * Test that a webhook's class-level request examples are resolved, and a
     * class declaring none resolves none.
     *
     * @return void
     */
    public function testResolvesAWebhooksRequestExamples(): void
    {
        $resolver = new ExampleDeclarationResolver;

        self::assertEquals([new RequestExample('created', 'webhooks/user-created.json')], $resolver->webhookRequests(UserCreatedWebhook::class));
        self::assertSame([], $resolver->webhookRequests(UserUpdatedWebhook::class));
    }

    /**
     * Test that a webhook's request example name declared twice fails.
     *
     * @return void
     */
    public function testWebhookRequestNameDeclaredTwiceFails(): void
    {
        $this->expectDuplicate(sprintf('The request example [created] is declared more than once on %s.', TwiceExampledWebhook::class));

        (new ExampleDeclarationResolver)->webhookRequests(TwiceExampledWebhook::class);
    }

    /**
     * Test that a path parameter example name declared twice fails.
     *
     * @return void
     */
    public function testPathParameterNameDeclaredTwiceFails(): void
    {
        $this->expectDuplicate(sprintf('The path parameter example [value] is declared more than once on %s::duplicated.', PathParameterExampleController::class));

        (new ExampleDeclarationResolver)->pathParameters(PathParameterExampleController::class, 'duplicated');
    }

    /**
     * Expect the resolution to fail with the duplicate message.
     *
     * @param  string  $message
     * @return void
     */
    private function expectDuplicate(string $message): void
    {
        $this->expectException(ExampleDeclarationException::class);
        $this->expectExceptionMessage($message);
    }
}
