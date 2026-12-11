<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;
use SineMacula\ApiToolkit\OpenApi\Attributes\ErrorExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestSchema;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseExample;
use SineMacula\ApiToolkit\OpenApi\Attributes\ResponseSchema;
use SineMacula\Http\Enums\HttpStatus;
use Tests\Fixtures\Enums\AppErrorCode;

/**
 * Fixture controller declaring request and error examples.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PathDeclaredExampleController
{
    /**
     * Sign a member in by password or passkey, showing one request example of
     * each and its own validation error.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')]
    #[RequestExample('password', 'auth/sign-in-password.json')]
    #[RequestExample('passkey', 'auth/sign-in-passkey.json')]
    #[RequestSchema(SignInRequestInput::class)]
    public function signIn(Request $request): void
    {
        $request->validate(SignInRequestInput::rules());
    }

    /**
     * Show a request, a response and an error example of a sign-in.
     *
     * @return void
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')]
    #[RequestExample('password', 'auth/sign-in-password.json')]
    #[RequestSchema(SignInRequestInput::class)]
    #[ResponseExample(HttpStatus::OK, 'signed-in', 'auth/signed-in.json')]
    #[ResponseSchema(SignedInShape::class)]
    public function remember(): void {}

    /**
     * Sign a member in, describing its passkey request, response and error
     * examples in Example Object files beside a raw password request.
     *
     * @return void
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.example.json')]
    #[RequestExample('password', 'auth/sign-in-password.json')]
    #[RequestExample('passkey', 'auth/sign-in-passkey.example.json')]
    #[RequestSchema(SignInRequestInput::class)]
    #[ResponseExample(HttpStatus::OK, 'signed-in', 'auth/signed-in.example.json')]
    #[ResponseSchema(SignedInShape::class)]
    public function describedSignIn(): void {}

    /**
     * Send a request example without documenting a request body.
     *
     * @return void
     */
    #[RequestExample('password', 'auth/sign-in-password.json')]
    public function undocumented(): void {}

    /**
     * Declare one request example name twice.
     *
     * @return void
     */
    #[RequestExample('password', 'auth/sign-in-password.json')]
    #[RequestExample('password', 'auth/sign-in-passkey.json')]
    public function duplicatedRequest(): void {}

    /**
     * Sign a member in, showing two cases of its validation error and a
     * malformed request.
     *
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\BadRequestException
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')]
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'wrong-password', 'auth/wrong-password-422.json')]
    #[ErrorExample(HttpStatus::BAD_REQUEST, ErrorCode::BAD_REQUEST, 'malformed', 'auth/sign-in-400.json')]
    #[RequestSchema(SignInRequestInput::class)]
    public function rejectedSignIn(): void
    {
        throw new BadRequestException;
    }

    /**
     * Show error examples of two codes interleaved on one status, and one name
     * on two statuses.
     *
     * @return void
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')]
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, AppErrorCode::WIDGET_FAILURE, 'widget-failed', 'auth/widget-422.json')]
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'wrong-password', 'auth/wrong-password-422.json')]
    #[ErrorExample(HttpStatus::BAD_REQUEST, ErrorCode::BAD_REQUEST, 'email-taken', 'auth/sign-in-400.json')]
    public function everyRejection(): void {}

    /**
     * Declare one error example name twice for a status, on two codes.
     *
     * @return void
     */
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, ErrorCode::INVALID_INPUT, 'email-taken', 'auth/sign-in-422.json')]
    #[ErrorExample(HttpStatus::UNPROCESSABLE_CONTENT, AppErrorCode::WIDGET_FAILURE, 'email-taken', 'auth/sign-up-422.json')]
    public function duplicatedError(): void {}
}
