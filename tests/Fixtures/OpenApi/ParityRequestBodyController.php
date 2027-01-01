<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestSchema;
use SineMacula\ApiToolkit\Support\PureEnumName;

/**
 * Fixture controller materialising the shared rule set through every source.
 *
 * Carries one action per request-body discovery path over the same rule set: a
 * type-hinted plain self-describing input, a type-hinted Payload, a type-hinted
 * FormRequest, and a directive naming the plain input. Apart from the payload's
 * defaults, the resolver must document a byte-identical body from each, which
 * is the flow-parity oracle. The plain input and the directive validate the
 * request themselves, as an application must. A sign-in action validates a
 * plain input whose fields depend on the value of another, and a subscribe
 * action one whose presence rules are rule objects, a narrowed action one whose
 * enum fields accept only some cases, a retyped action one whose type rules
 * accept only some of an enum's values, and an endpoint action one whose rule
 * object describes its schema. A defaults action echoes the values a payload
 * holds for the fields it was sent without.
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

    /**
     * Validate the type-hinted plain input's narrowed enum fields.
     *
     * @param  \Tests\Fixtures\OpenApi\NarrowedEnumRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function narrowed(NarrowedEnumRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Validate the type-hinted plain input's enum fields, whose type rules
     * accept only some of the enum's values.
     *
     * @param  \Tests\Fixtures\OpenApi\RetypedEnumRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function retyped(RetypedEnumRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Register an endpoint from a type-hinted plain input whose rule object
     * describes its schema.
     *
     * @param  \Tests\Fixtures\OpenApi\DescribedRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function endpoint(DescribedRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Validate the type-hinted plain input's fields requiring keys.
     *
     * @param  \Tests\Fixtures\OpenApi\RequiredKeysRequestInput  $input
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function requiredKeys(RequiredKeysRequestInput $input, Request $request): void
    {
        $request->validate($input::rules());
    }

    /**
     * Echo the value of each property of a type-hinted payload, an enum case in
     * its wire form.
     *
     * @param  \Tests\Fixtures\OpenApi\DefaultedPayload  $input
     * @return \Illuminate\Http\JsonResponse
     */
    public function defaults(DefaultedPayload $input): JsonResponse
    {
        return new JsonResponse([
            'name'        => $input->name,
            'notify'      => $input->notify,
            'retry_limit' => $input->retryLimit,
            'magnitude'   => $input->magnitude->value,
            'platform'    => PureEnumName::of($input->platform),
            'labels'      => $input->labels,
            'note'        => $input->note,
        ]);
    }
}
