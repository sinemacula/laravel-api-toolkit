<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Http\Request;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestSchema;

/**
 * Fixture controller materialising the shared rule set through every source.
 *
 * Carries one action per request-body discovery path over the same rule set: a
 * type-hinted plain self-describing input, a type-hinted Payload, a type-hinted
 * FormRequest, and a directive naming the plain input. The resolver must
 * document a byte-identical body from each, which is the flow-parity oracle.
 * The plain input and the directive validate the request themselves, as an
 * application must. A sign-in action validates a plain input whose fields
 * depend on the value of another, and a subscribe action one whose presence
 * rules are rule objects.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class ParityRequestBodyController
{
    /**
     * Create a resource from a type-hinted plain self-describing input.
     *
     * @param  \Tests\Fixtures\OpenApi\ParityInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function plain(ParityInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Create a resource from a type-hinted Payload.
     *
     * @param  \Tests\Fixtures\OpenApi\ParityPayload  $input
     * @return void
     */
    public function payload(ParityPayload $input): void {}

    /**
     * Create a resource from a type-hinted FormRequest.
     *
     * @param  \Tests\Fixtures\OpenApi\ParityFormRequest  $request
     * @return void
     */
    public function formRequest(ParityFormRequest $request): void {}

    /**
     * Create a resource from a directive naming the plain self-describing
     * input.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    #[RequestSchema(ParityInput::class)]
    public function attribute(Request $request): void
    {
        $request->validate(ParityInput::rules());
    }

    /**
     * Sign in with the method the type-hinted plain input names.
     *
     * @param  \Tests\Fixtures\OpenApi\SignInRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function signIn(SignInRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Subscribe with the fields the type-hinted plain input's newsletter choice
     * demands.
     *
     * @param  \Tests\Fixtures\OpenApi\SubscriptionRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function subscribe(SubscriptionRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }
}
