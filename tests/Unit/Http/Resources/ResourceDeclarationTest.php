<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Resources;

use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Attributes\ForModel;
use SineMacula\ApiToolkit\Http\Resources\ApiResource;
use SineMacula\ApiToolkit\Http\Resources\ResourceDeclaration;
use Tests\Fixtures\Discovery\Additional\MemberResource;
use Tests\Fixtures\Discovery\Additional\MemberSummaryResource;
use Tests\Fixtures\Discovery\Invalid\AbstractAttributedResource;
use Tests\Fixtures\Discovery\Invalid\AttributedPlainClass;
use Tests\Fixtures\Discovery\Multi\MultiModelResource;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\TestCase;

/**
 * Tests for the resource declaration reader.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceDeclaration::class)]
final class ResourceDeclarationTest extends TestCase
{
    /**
     * Test that a resource's models are split by whether it is canonical.
     *
     * @return void
     */
    public function testModelsAreSplitByWhetherTheResourceIsCanonical(): void
    {
        $canonical  = new ResourceDeclaration(MemberResource::class);
        $additional = new ResourceDeclaration(MemberSummaryResource::class);

        self::assertSame([[User::class], []], [$canonical->canonicalModels(), $canonical->additionalModels()]);
        self::assertSame([[], [User::class]], [$additional->canonicalModels(), $additional->additionalModels()]);
        self::assertSame([User::class, Post::class], (new ResourceDeclaration(MultiModelResource::class))->canonicalModels());
    }

    /**
     * Provide classes discovery finds, with whether each is a resource.
     *
     * @return iterable<string, array{class-string, bool}>
     */
    public static function classProvider(): iterable
    {
        yield 'a resource' => [MemberResource::class, true];
        yield 'an abstract resource' => [AbstractAttributedResource::class, false];
        yield 'a plain class' => [AttributedPlainClass::class, false];

        $untyped = new class (null) extends ApiResource {
            /**
             * Return the resource schema.
             *
             * @return array<string, array<string, mixed>>
             */
            #[\Override]
            public static function schema(): array
            {
                return [];
            }
        };

        yield 'a resource without a type' => [$untyped::class, false];
    }

    /**
     * Test that only an instantiable resource with a type is a resource.
     *
     * @param  class-string  $class
     * @param  bool  $expected
     * @return void
     */
    #[DataProvider('classProvider')]
    public function testOnlyAnInstantiableTypedResourceIsAResource(string $class, bool $expected): void
    {
        $declaration = new ResourceDeclaration($class);

        self::assertSame($expected, $declaration->isResource());
        self::assertSame($expected, $declaration->diagnose(User::class) === null);
    }

    /**
     * Test that an additional model that is missing or not an Eloquent model is
     * warned of, keeping the models after it.
     *
     * @return void
     */
    public function testUnpresentableAdditionalModelsAreWarnedOf(): void
    {
        $warnings = [];

        Log::shouldReceive('warning')->twice()->andReturnUsing(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        $resource = new #[ForModel('Missing', canonical: false)] // @phpstan-ignore argument.type
        #[ForModel(\stdClass::class, canonical: false)] // @phpstan-ignore argument.type
        #[ForModel(User::class, canonical: false)]
        class (null) extends ApiResource {
            /** @var string */
            public const string RESOURCE_TYPE = 'loose';

            /**
             * Return the resource schema.
             *
             * @return array<string, array<string, mixed>>
             */
            #[\Override]
            public static function schema(): array
            {
                return [];
            }
        };

        self::assertSame([User::class], (new ResourceDeclaration($resource::class))->additionalModels());
        self::assertSame([
            sprintf('Resource discovery skipped [%s]: its declared model [Missing] does not exist.', $resource::class),
            sprintf('Resource discovery skipped [%s]: its declared model [stdClass] is not an Eloquent model.', $resource::class),
        ], $warnings);
    }
}
