<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Validation\Rule;
use SineMacula\ApiToolkit\OpenApi\Contracts\DefinesFieldExamples;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Fixture rules source signing in with either a password or a passkey.
 *
 * Each method requires its own fields and prohibits the other's, and the
 * passkey credential is a bare array holding a JSON object. The examples pick
 * the passkey method, so the generated example takes its branch.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class SignInRequestInput implements DefinesFieldExamples, DefinesInputSchema
{
    /**
     * Return the Laravel validation rules for the request.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function rules(): array
    {
        return [
            'method'     => ['required', Rule::in(['password', 'passkey'])],
            'email'      => ['required_if:method,password', 'prohibited_unless:method,password', 'email'],
            'password'   => ['required_if:method,password', 'prohibited_unless:method,password', 'string'],
            'challenge'  => ['required_if:method,passkey', 'prohibited_unless:method,passkey', 'uuid'],
            'credential' => ['required_if:method,passkey', 'prohibited_unless:method,passkey', 'array'],
        ];
    }

    /**
     * Return the example values keyed by rules key.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function fieldExamples(): array
    {
        return [
            'method'     => 'passkey',
            'credential' => ['id' => 'credential-id', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'e30']],
        ];
    }
}
