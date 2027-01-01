<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\OpenApi\Builder\EnvelopeBuilder;
use SineMacula\ApiToolkit\OpenApi\Builder\SuccessResponseBuilder;
use SineMacula\ApiToolkit\OpenApi\Contracts\MetadataCatalogue;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseHeaderCollisionException;
use SineMacula\ApiToolkit\OpenApi\Exceptions\ResponseStatusConflictException;
use SineMacula\ApiToolkit\OpenApi\Resolution\ClassSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseHeaderResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseSchemaResolver;
use SineMacula\ApiToolkit\OpenApi\Resolution\ResponseStatusResolver;
use SineMacula\ApiToolkit\OpenApi\Schema\DefinedSchemaRegistry;
use Tests\Fixtures\OpenApi\PathHeaderCollisionController;
use Tests\Fixtures\OpenApi\PathResponseHeaderController;
use Tests\Fixtures\OpenApi\PathResponseSchemaController;
use Tests\Fixtures\OpenApi\PathResponseStatusController;
use Tests\Fixtures\OpenApi\PathStatusConflictController;
use Tests\Fixtures\OpenApi\PathStatusUserController;
use Tests\Fixtures\Resources\UserResource;
use Tests\TestCase;

/**
 * Tests for the success response builder.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(SuccessResponseBuilder::class)]
final class SuccessResponseBuilderTest extends TestCase
{
    /** The header every action of the status fixtures declares */
    private const array REQUEST_ID_HEADER = ['X-Request-Id' => ['schema' => ['type' => 'string']]];

    /** The total-count header the exporter emits on a collection */
    private const array TOTAL_COUNT_HEADER = ['Total-Count' => ['$ref' => '#/components/headers/Total-Count']];

    /** The replay header the route of an idempotent write emits */
    private const array REPLAYED_HEADER = ['Idempotent-Replayed' => ['schema' => ['type' => 'string', 'enum' => ['true']]]];

    /** The reference to the widget shape's component */
    private const string WIDGET_REF = '#/components/schemas/WidgetShape';

    /** A body standing in for the one the exporter derives */
    private const array CONTENT = ['application/json' => ['schema' => ['type' => 'object']]];

    /**
     * Test that the body is the shape the action's response schema declares.
     *
     * @return void
     */
    public function testBodyIsTheDeclaredSchema(): void
    {
        self::assertSame(
            ['content' => ['application/json' => ['schema' => (new EnvelopeBuilder)->singleEnvelope(self::WIDGET_REF)]]],
            $this->builder()->body(PathResponseStatusController::class, 'queue'),
        );
    }

    /**
     * Test that a declared collection's body documents the total-count header
     * its length-aware page carries.
     *
     * @return void
     */
    public function testCollectionBodyCarriesTheTotalCountHeader(): void
    {
        self::assertSame(
            [
                'headers' => self::TOTAL_COUNT_HEADER,
                'content' => ['application/json' => ['schema' => (new EnvelopeBuilder)->anyCollectionEnvelopeFor(['$ref' => self::WIDGET_REF])]],
            ],
            $this->builder()->body(PathResponseSchemaController::class, 'widgets'),
        );
    }

    /**
     * Test that the body falls back to the undocumented envelope.
     *
     * @return void
     */
    public function testBodyFallsBackToTheUndocumentedEnvelope(): void
    {
        self::assertSame(
            ['content' => ['application/json' => ['schema' => (new EnvelopeBuilder)->undocumentedEnvelope()]]],
            $this->builder()->body(PathResponseStatusController::class, 'bare'),
        );
    }

    /**
     * Test that a response schema replaces the resource only when it differs.
     *
     * @return void
     */
    public function testReplacesResourceFollowsTheResponseSchema(): void
    {
        $builder = $this->builder();

        self::assertTrue($builder->replacesResource(PathResponseSchemaController::class, 'widget', UserResource::class, false));
        self::assertTrue($builder->replacesResource(PathResponseSchemaController::class, 'list', UserResource::class, false));
        self::assertFalse($builder->replacesResource(PathResponseSchemaController::class, 'list', UserResource::class, true));
        self::assertFalse($builder->replacesResource(PathResponseSchemaController::class, 'bare', UserResource::class, false));
    }

    /**
     * Test that an action has no content only when it declares 204 or 205.
     *
     * @return void
     */
    public function testHasNoContentFollowsTheDeclaredStatus(): void
    {
        $builder = $this->builder();

        self::assertTrue($builder->hasNoContent(PathStatusUserController::class, 'update'));
        self::assertTrue($builder->hasNoContent(PathResponseStatusController::class, 'reset'));
        self::assertFalse($builder->hasNoContent(PathStatusUserController::class, 'index'));
        self::assertFalse($builder->hasNoContent(PathStatusUserController::class, 'show'));
        self::assertFalse($builder->hasNoContent(PathStatusUserController::class, 'store'));
        self::assertFalse($builder->hasNoContent(null, 'update'));
    }

    /**
     * Test that a response is untouched without a declared status or header.
     *
     * @return void
     */
    public function testAnUndeclaredResponseIsUntouched(): void
    {
        $responses = ['200' => ['description' => 'Done.', 'content' => self::CONTENT]];

        self::assertSame($responses, $this->builder()->declare($responses, PathResponseHeaderController::class, 'bare'));
        self::assertSame($responses, $this->builder()->declare($responses, null, \Closure::class));
    }

    /**
     * Test that declaring the default status only adds the declared headers.
     *
     * @return void
     */
    public function testDeclaringTheDefaultStatusKeepsTheResponse(): void
    {
        self::assertSame(
            [200 => ['description' => 'Done.', 'headers' => self::REQUEST_ID_HEADER, 'content' => self::CONTENT]],
            $this->builder()->declare(['200' => ['description' => 'Done.', 'content' => self::CONTENT]], PathStatusUserController::class, 'show'),
        );
    }

    /**
     * Test that a no-content status drops the body and exporter headers.
     *
     * @return void
     */
    public function testANoContentStatusDropsTheBodyAndExporterHeaders(): void
    {
        $responses = ['200' => ['description' => 'Done.', 'headers' => self::TOTAL_COUNT_HEADER, 'content' => self::CONTENT]];

        self::assertSame(
            [204 => ['description' => 'No Content.', 'headers' => self::REQUEST_ID_HEADER]],
            $this->builder()->declare($responses, PathStatusUserController::class, 'update'),
        );
    }

    /**
     * Test that another status keeps the body, then the declared headers.
     *
     * @return void
     */
    public function testAnyOtherStatusKeepsTheResponse(): void
    {
        $responses = ['200' => ['description' => 'Done.', 'headers' => self::TOTAL_COUNT_HEADER, 'content' => self::CONTENT]];

        self::assertSame(
            [206 => ['description' => 'Partial Content.', 'headers' => [...self::TOTAL_COUNT_HEADER, ...self::REQUEST_ID_HEADER], 'content' => self::CONTENT]],
            $this->builder()->declare($responses, PathStatusUserController::class, 'index'),
        );
    }

    /**
     * Test that another status takes its declared description in place of the
     * reason phrase.
     *
     * @return void
     */
    public function testAnotherStatusTakesItsDeclaredDescription(): void
    {
        self::assertSame(
            [202 => [
                'description' => 'The export was queued.',
                'headers'     => self::REQUEST_ID_HEADER,
                'content'     => ['application/json' => ['schema' => (new EnvelopeBuilder)->singleEnvelope(self::WIDGET_REF)]],
            ]],
            $this->builder()->declare(['200' => ['description' => 'Done.']], PathResponseStatusController::class, 'export'),
        );
    }

    /**
     * Test that a no-content status takes its declared description.
     *
     * @return void
     */
    public function testANoContentStatusTakesItsDeclaredDescription(): void
    {
        self::assertSame(
            [204 => ['description' => 'The session was ended.', 'headers' => self::REQUEST_ID_HEADER]],
            $this->builder()->declare(['200' => ['description' => 'Done.', 'content' => self::CONTENT]], PathResponseStatusController::class, 'signOut'),
        );
    }

    /**
     * Test that declaring the default status with a description replaces only
     * the generated description.
     *
     * @return void
     */
    public function testDeclaringTheDefaultStatusWithADescriptionReplacesIt(): void
    {
        self::assertSame(
            [200 => ['description' => 'The session was refreshed.', 'headers' => self::REQUEST_ID_HEADER, 'content' => self::CONTENT]],
            $this->builder()->declare(['200' => ['description' => 'Done.', 'content' => self::CONTENT]], PathResponseStatusController::class, 'refresh'),
        );
    }

    /**
     * Test that a body-carrying status gives a bodyless response its body.
     *
     * @return void
     */
    public function testABodyStatusGivesABodylessResponseItsBody(): void
    {
        self::assertSame(
            [200 => [
                'description' => 'OK.',
                'headers'     => self::REQUEST_ID_HEADER,
                'content'     => ['application/json' => ['schema' => (new EnvelopeBuilder)->singleEnvelope(self::WIDGET_REF)]],
            ]],
            $this->builder()->declare(['204' => ['description' => 'Deleted.']], PathResponseStatusController::class, 'destroy'),
        );
    }

    /**
     * Test that redeclaring a header the exporter emits, under any case, fails.
     *
     * @return void
     */
    public function testRedeclaringAnExporterHeaderFails(): void
    {
        $this->expectException(ResponseHeaderCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The TOTAL-COUNT header declared for %s::index is emitted by the exporter and cannot be redeclared',
            PathHeaderCollisionController::class,
        ));

        $this->builder()->declare(['200' => ['description' => 'Done.', 'headers' => self::TOTAL_COUNT_HEADER]], PathHeaderCollisionController::class, 'index');
    }

    /**
     * Test that the headers the route emits survive a declared no-content
     * status, ahead of the declared headers.
     *
     * @return void
     */
    public function testEmittedHeadersSurviveADeclaredStatus(): void
    {
        $responses = ['200' => ['description' => 'Done.', 'headers' => self::TOTAL_COUNT_HEADER, 'content' => self::CONTENT]];

        self::assertSame(
            [204 => ['description' => 'No Content.', 'headers' => [...self::REPLAYED_HEADER, ...self::REQUEST_ID_HEADER]]],
            $this->builder()->declare($responses, PathStatusUserController::class, 'update', self::REPLAYED_HEADER),
        );
    }

    /**
     * Test that redeclaring a header the route emits, under any case, fails.
     *
     * @return void
     */
    public function testRedeclaringAnEmittedHeaderFails(): void
    {
        $this->expectException(ResponseHeaderCollisionException::class);
        $this->expectExceptionMessage(sprintf(
            'The idempotent-replayed header declared for %s::store is emitted by the exporter and cannot be redeclared',
            PathHeaderCollisionController::class,
        ));

        $this->builder()->declare(['201' => ['description' => 'Created.']], PathHeaderCollisionController::class, 'store', self::REPLAYED_HEADER);
    }

    /**
     * Test that a body declared beside a no-content status fails.
     *
     * @return void
     */
    public function testABodyBesideANoContentStatusFails(): void
    {
        $this->expectException(ResponseStatusConflictException::class);

        $this->builder()->declare(['200' => ['description' => 'Done.']], PathStatusConflictController::class, 'update');
    }

    /**
     * Test that the headers of a body are added ahead of the emitted ones only
     * where the response has a body.
     *
     * @return void
     */
    public function testBodyHeadersFollowTheBody(): void
    {
        $etag    = (new EnvelopeBuilder)->entityTagHeaders();
        $with    = $this->builder()->declare(['200' => ['description' => 'Done.', 'content' => self::CONTENT]], null, 'show', self::REPLAYED_HEADER, $etag);
        $without = $this->builder()->declare(['204' => ['description' => 'Deleted.']], null, 'destroy', self::REPLAYED_HEADER, $etag);

        self::assertSame(['200' => ['description' => 'Done.', 'headers' => [...$etag, ...self::REPLAYED_HEADER], 'content' => self::CONTENT]], $with);
        self::assertSame(['204' => ['description' => 'Deleted.', 'headers' => self::REPLAYED_HEADER]], $without);
    }

    /**
     * Build a success response builder over a catalogue registering nothing.
     *
     * @return \SineMacula\ApiToolkit\OpenApi\Builder\SuccessResponseBuilder
     */
    private function builder(): SuccessResponseBuilder
    {
        $catalogue = self::createStub(MetadataCatalogue::class);
        $catalogue->method('getResourceMap')->willReturn([]);

        return new SuccessResponseBuilder(
            new EnvelopeBuilder,
            new ResponseSchemaResolver(new ClassSchemaResolver($catalogue, new DefinedSchemaRegistry), new EnvelopeBuilder),
            new ResponseHeaderResolver,
            new ResponseStatusResolver,
        );
    }
}
