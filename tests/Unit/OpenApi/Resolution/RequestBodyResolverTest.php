<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException;
use SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldSchemaBuilder;
use SineMacula\ApiToolkit\OpenApi\Schema\RuleNormaliser;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use Tests\Fixtures\OpenApi\ConflictingRuleRequestInput;
use Tests\Fixtures\OpenApi\HttpsUrl;
use Tests\Fixtures\OpenApi\ParityRequestBodyController;
use Tests\Fixtures\OpenApi\PathBodylessRequestController;
use Tests\Fixtures\OpenApi\PathBodyPresenceController;
use Tests\Fixtures\OpenApi\PathExampleController;
use Tests\Fixtures\OpenApi\PathRequestBodyController;
use Tests\Fixtures\OpenApi\TopLevelListRequestInput;
use Tests\TestCase;

/**
 * Tests for the request-body resolver.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequestBodyResolver::class)]
final class RequestBodyResolverTest extends TestCase
{
    /**
     * Test that a directive-named source resolves a required JSON body.
     *
     * @return void
     */
    public function testDirectiveSourceResolvesJsonBody(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'store');

        self::assertNotNull($body);
        self::assertTrue($body['required']);
        self::assertIsArray($body['content']);
        self::assertArrayHasKey('application/json', $body['content']);
        self::assertArrayHasKey('title', $body['content']['application/json']['schema']['properties']);
    }

    /**
     * Test that a type-hinted Payload parameter is discovered.
     *
     * @return void
     */
    public function testTypeHintedParameterIsDiscovered(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'update');

        self::assertSame([
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'title'      => ['type' => 'string'],
                            'quantity'   => ['type' => ['integer', 'null']],
                            'status'     => ['anyOf' => [['$ref' => '#/components/schemas/StubStatusEnum'], ['type' => 'null']]],
                            'unit_price' => ['type' => ['integer', 'null']],
                        ],
                        'required' => ['title'],
                    ],
                ],
            ],
        ], $body);
    }

    /**
     * Test that a rules source following a bound model or a scalar documents
     * the body it documents alone.
     *
     * @return void
     */
    public function testRulesSourceAfterAnotherParameterIsDiscovered(): void
    {
        $resolver = $this->resolver();

        self::assertNotNull($resolver->resolve(PathRequestBodyController::class, 'updateBound'));
        self::assertSame($resolver->resolve(PathRequestBodyController::class, 'formRequest'), $resolver->resolve(PathRequestBodyController::class, 'updateBound'));
        self::assertNotNull($resolver->resolve(PathRequestBodyController::class, 'updateScalar'));
        self::assertSame($resolver->resolve(PathRequestBodyController::class, 'update'), $resolver->resolve(PathRequestBodyController::class, 'updateScalar'));
    }

    /**
     * Test that a directive wins over a competing type-hinted parameter.
     *
     * @return void
     */
    public function testDirectiveWinsOverTypeHint(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'both');

        self::assertNotNull($body);

        $properties = $body['content']['application/json']['schema']['properties'];

        self::assertIsArray($properties);
        self::assertArrayHasKey('summary', $properties);
        self::assertArrayNotHasKey('quantity', $properties);
    }

    /**
     * Test that an action without a directive or rules source has no body.
     *
     * @return void
     */
    public function testActionWithoutSourceResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathRequestBodyController::class, 'index'));
    }

    /**
     * Test that a source with a binary field is served as multipart.
     *
     * @return void
     */
    public function testBinaryFieldForcesMultipart(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'upload');

        self::assertNotNull($body);
        self::assertIsArray($body['content']);
        self::assertArrayHasKey('multipart/form-data', $body['content']);
    }

    /**
     * Test that a file rule object serves the body as multipart.
     *
     * @return void
     */
    public function testFileRuleObjectForcesMultipart(): void
    {
        self::assertSame([
            'content' => [
                'multipart/form-data' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => ['document' => ['type' => 'string', 'format' => 'binary']],
                    ],
                ],
            ],
        ], $this->resolver()->resolve(PathBodyPresenceController::class, 'upload'));
    }

    /**
     * Test that a body of optional fields is not required.
     *
     * @return void
     */
    public function testBodyOfOptionalFieldsIsNotRequired(): void
    {
        $body = $this->resolver()->resolve(PathBodyPresenceController::class, 'optional');

        self::assertNotNull($body);
        self::assertArrayNotHasKey('required', $body);
        self::assertIsArray($body['content']);
        self::assertArrayHasKey('application/json', $body['content']);
    }

    /**
     * Test that a body needing one of two fields is required.
     *
     * @return void
     */
    public function testBodyNeedingEitherOfTwoFieldsIsRequired(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->resolve(PathBodyPresenceController::class, 'either')['required'] ?? false);
        self::assertTrue($resolver->resolve(PathBodyPresenceController::class, 'eitherPairs')['required'] ?? false);
    }

    /**
     * Test that a body whose fields are required only alongside others is not
     * required.
     *
     * @return void
     */
    public function testBodyOfConditionallyRequiredFieldsIsNotRequired(): void
    {
        $body = $this->resolver()->resolve(PathBodyPresenceController::class, 'conditional');

        self::assertNotNull($body);
        self::assertArrayNotHasKey('required', $body);
    }

    /**
     * Test that a body is required when the branch an empty body takes of a
     * condition on another field's value requires a field, and only then.
     *
     * @return void
     */
    public function testBodyIsRequiredByTheConditionBranchAnEmptyBodyTakes(): void
    {
        $resolver = $this->resolver();

        self::assertTrue($resolver->resolve(PathBodyPresenceController::class, 'requiredUnless')['required'] ?? false);
        self::assertArrayNotHasKey('required', $resolver->resolve(PathBodyPresenceController::class, 'nullValue') ?? []);
    }

    /**
     * Test that a FormRequest whose rules() throws documents no body.
     *
     * @return void
     */
    public function testThrowingFormRequestResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathRequestBodyController::class, 'throwing'));
    }

    /**
     * Test that a closure route resolves to null.
     *
     * @return void
     */
    public function testClosureRouteResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(null, 'store'));
    }

    /**
     * Test that a type-hinted FormRequest source is discovered.
     *
     * @return void
     */
    public function testFormRequestSourceResolvesJsonBody(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'formRequest');

        self::assertSame([
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'name'  => ['type' => 'string', 'maxLength' => 255],
                            'email' => ['type' => 'string', 'format' => 'email'],
                        ],
                        'required' => ['name', 'email'],
                    ],
                ],
            ],
        ], $body);
    }

    /**
     * Test that a FormRequest whose rules() takes a dependency is read with it
     * injected.
     *
     * @return void
     */
    public function testFormRequestWithInjectedRulesDependencyResolvesItsBody(): void
    {
        self::assertSame([
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => ['nickname' => ['type' => 'string']],
                        'required'   => ['nickname'],
                    ],
                ],
            ],
        ], $this->resolver()->resolve(PathRequestBodyController::class, 'injected'));
    }

    /**
     * Test that a FormRequest declaring no rules() documents no body.
     *
     * @return void
     */
    public function testRulelessFormRequestResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathRequestBodyController::class, 'ruleless'));
    }

    /**
     * Test that a FormRequest with static rules is read through them.
     *
     * @return void
     */
    public function testHybridSourceReadThroughStaticRules(): void
    {
        $body = $this->resolver()->resolve(PathRequestBodyController::class, 'hybrid');

        self::assertSame([
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'headline' => ['type' => 'string'],
                        ],
                        'required' => ['headline'],
                    ],
                ],
            ],
        ], $body);
    }

    /**
     * Test that a FormRequest whose rules() is not an array has no body.
     *
     * @return void
     */
    public function testNonArrayFormRequestResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathRequestBodyController::class, 'nonArray'));
    }

    /**
     * Test that a parameter not typed as a single class resolves to null.
     *
     * @return void
     */
    public function testNonNamedTypeParameterResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathRequestBodyController::class, 'unionParam'));
    }

    /**
     * Test that every discovery path documents a byte-identical body, but for
     * the defaults a payload's omitted fields take.
     *
     * @return void
     */
    public function testAllDiscoveryPathsDocumentIdenticalBodyButForPayloadDefaults(): void
    {
        $expected = [
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'title'   => ['type' => 'string', 'maxLength' => 255],
                            'summary' => ['type' => ['string', 'null']],
                            'tags'    => ['type' => 'array', 'items' => ['type' => 'string']],
                            'status'  => ['enum' => ['active', 'inactive', 'banned']],
                            'email'   => ['type' => 'string', 'format' => 'email'],
                        ],
                        'required' => ['title', 'email'],
                    ],
                ],
            ],
        ];

        $payload = $expected;

        $payload['content']['application/json']['schema']['properties']['tags']['default'] = [];

        $resolver = $this->resolver();

        self::assertSame($expected, $resolver->resolve(ParityRequestBodyController::class, 'plain'));
        self::assertSame($payload, $resolver->resolve(ParityRequestBodyController::class, 'payload'));
        self::assertSame($expected, $resolver->resolve(ParityRequestBodyController::class, 'formRequest'));
        self::assertSame($expected, $resolver->resolve(ParityRequestBodyController::class, 'attribute'));
    }

    /**
     * Test that a top-level list rules source documents no body.
     *
     * @return void
     */
    public function testPropertylessSchemaResolvesToNull(): void
    {
        $schema = (new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder))
            ->translate(TopLevelListRequestInput::rules(), TopLevelListRequestInput::class);

        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $schema);
        self::assertNull($this->resolver()->resolve(PathBodylessRequestController::class, 'listPayload'));
    }

    /**
     * Test that a directive naming an unusable class documents no body.
     *
     * @return void
     */
    public function testDirectiveNamingNonRulesSourceResolvesToNull(): void
    {
        self::assertNull($this->resolver()->resolve(PathBodylessRequestController::class, 'foreignSource'));
    }

    /**
     * Test that the field examples of the source a directive names, or a
     * parameter type-hints, reach the body.
     *
     * @return void
     */
    public function testSourceFieldExamplesReachTheBody(): void
    {
        $signUp = $this->resolver()->resolve(PathExampleController::class, 'signUp');
        $rename = $this->resolver()->resolve(PathExampleController::class, 'rename');

        self::assertNotNull($signUp);
        self::assertNotNull($rename);
        self::assertSame(['ABC'], $signUp['content']['application/json']['schema']['properties']['code']['examples']);
        self::assertSame(['Ada Lovelace'], $rename['content']['application/json']['schema']['properties']['name']['examples']);
    }

    /**
     * Test that the descriptions a source gives its fields, and the schema its
     * rule object describes, reach the body.
     *
     * @return void
     */
    public function testSourceFieldDescriptionsAndRuleSchemasReachTheBody(): void
    {
        self::assertSame([
            'required' => true,
            'content'  => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'endpoint' => ['type' => 'string', 'format' => 'uri', 'pattern' => '^https://', 'description' => 'The URL deliveries are posted to.'],
                            'active'   => ['type' => 'boolean', 'description' => 'Whether deliveries are sent.'],
                            'headers'  => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => ['name' => ['type' => 'string', 'description' => 'The name of the header.']],
                                    'required'   => ['name'],
                                ],
                                'description' => 'The headers each delivery carries.',
                            ],
                        ],
                        'required' => ['endpoint'],
                    ],
                ],
            ],
        ], $this->resolver()->resolve(PathRequestBodyController::class, 'described'));
    }

    /**
     * Test that a rule object contradicting its field's rules fails, naming the
     * rules source.
     *
     * @return void
     */
    public function testRuleObjectContradictingItsFieldFailsNamingTheSource(): void
    {
        $this->expectException(FieldDocumentationException::class);
        $this->expectExceptionMessage(sprintf(
            'The schema of the rule [%s] on the field [contact] of %s sets [format] to a value its rules already set otherwise.',
            HttpsUrl::class,
            ConflictingRuleRequestInput::class,
        ));

        $this->resolver()->resolve(PathRequestBodyController::class, 'conflicting');
    }

    /**
     * Build a resolver over the real translator graph.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\RequestBodyResolver
     */
    private function resolver(): RequestBodyResolver
    {
        return new RequestBodyResolver(new RulesToSchemaTranslator(new RuleNormaliser, new FieldSchemaBuilder));
    }
}
