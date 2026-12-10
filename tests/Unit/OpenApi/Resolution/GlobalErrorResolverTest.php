<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Resolution;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\ValidatePostSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\ConflictException;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\Exceptions\MaintenanceModeException;
use SineMacula\ApiToolkit\Exceptions\NotAllowedException;
use SineMacula\ApiToolkit\Exceptions\NotFoundException;
use SineMacula\ApiToolkit\Exceptions\ServiceUnavailableException;
use SineMacula\ApiToolkit\Http\Middleware\PreventRequestsDuringMaintenance;
use SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver;
use Symfony\Component\HttpKernel\Exception\HttpException as SymfonyHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\Fixtures\Middleware\PreventRequestsDuringUpgrade;
use Tests\TestCase;

/**
 * Tests for the GlobalErrorResolver.
 *
 * The application replaces Laravel's maintenance middleware with its own, as
 * its bootstrap's middleware configuration would.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(GlobalErrorResolver::class)]
final class GlobalErrorResolverTest extends TestCase
{
    /**
     * Provide global stacks, with the maintenance refusal each gives.
     *
     * @return iterable<string, array{list<string>, list<class-string>}>
     */
    public static function stackProvider(): iterable
    {
        yield 'the toolkit middleware' => [[HandleCors::class, PreventRequestsDuringMaintenance::class, ValidatePostSize::class], [MaintenanceModeException::class]];
        yield 'Laravel middleware' => [[HandleCors::class, FrameworkMaintenance::class], [ServiceUnavailableException::class]];
        yield 'a subclass of Laravel middleware' => [[PreventRequestsDuringUpgrade::class], [ServiceUnavailableException::class]];
        yield 'the toolkit middleware first' => [[PreventRequestsDuringMaintenance::class, FrameworkMaintenance::class], [MaintenanceModeException::class]];
        yield 'Laravel middleware first' => [[FrameworkMaintenance::class, PreventRequestsDuringMaintenance::class], [ServiceUnavailableException::class]];
        yield 'no maintenance middleware' => [[HandleCors::class, ValidatePostSize::class], []];
    }

    /**
     * Test that the router's refusals are followed by the refusal of the first
     * maintenance middleware in the global stack, as the handler renders it.
     *
     * @param  list<string>  $stack
     * @param  list<class-string>  $maintenance
     * @return void
     */
    #[DataProvider('stackProvider')]
    public function testListsTheRoutersRefusalsAndTheMaintenanceRefusal(array $stack, array $maintenance): void
    {
        self::assertSame([NotFoundException::class, NotAllowedException::class, ...$maintenance], $this->resolver($stack)->exceptions());
    }

    /**
     * Provide remapped exceptions, with the global stack and the refusals the
     * remap gives.
     *
     * @return iterable<string, array{class-string, list<string>, list<class-string>}>
     */
    public static function remapProvider(): iterable
    {
        yield 'route not found' => [NotFoundHttpException::class, [], [ConflictException::class, NotAllowedException::class]];
        yield 'method not allowed' => [MethodNotAllowedHttpException::class, [], [NotFoundException::class, ConflictException::class]];
        yield 'a 503 under Laravel middleware' => [
            ServiceUnavailableHttpException::class,
            [FrameworkMaintenance::class],
            [NotFoundException::class, NotAllowedException::class, ConflictException::class],
        ];
        yield 'an HTTP exception under Laravel middleware' => [
            SymfonyHttpException::class,
            [FrameworkMaintenance::class],
            [NotFoundException::class, NotAllowedException::class, ConflictException::class],
        ];
        yield 'an HTTP exception under the toolkit middleware' => [
            SymfonyHttpException::class,
            [PreventRequestsDuringMaintenance::class],
            [NotFoundException::class, NotAllowedException::class, MaintenanceModeException::class],
        ];
    }

    /**
     * Test that a remap of an exception the router or the maintenance
     * middleware throws is followed as the handler follows it.
     *
     * @param  class-string  $source
     * @param  list<string>  $stack
     * @param  list<class-string>  $expected
     * @return void
     */
    #[DataProvider('remapProvider')]
    public function testFollowsARemapOfTheThrownException(string $source, array $stack, array $expected): void
    {
        config()->set('api-toolkit.exceptions.map', [$source => ConflictException::class]);

        self::assertSame($expected, $this->resolver($stack, ExceptionMap::fromConfig())->exceptions());
    }

    /**
     * Test that the toolkit middleware registered by hand with the swap
     * disabled still gives the maintenance code, the stack and not the setting
     * deciding.
     *
     * @return void
     */
    public function testHandRegisteredToolkitMiddlewareGivesTheMaintenanceCodeWithTheSwapDisabled(): void
    {
        config()->set('api-toolkit.middleware.maintenance_mode_swap.enabled', false);

        self::assertContains(MaintenanceModeException::class, $this->resolver([PreventRequestsDuringMaintenance::class])->exceptions());
    }

    /**
     * Test that a kernel other than the framework's lists only the router's
     * refusals.
     *
     * @return void
     */
    public function testOtherKernelListsOnlyTheRoutersRefusals(): void
    {
        $resolver = new GlobalErrorResolver(ExceptionMap::defaults(), self::createStub(Kernel::class));

        self::assertSame([NotFoundException::class, NotAllowedException::class], $resolver->exceptions());
    }

    /**
     * Test that the booted application's global stack is read as its middleware
     * configuration left it.
     *
     * @return void
     */
    public function testReadsTheBootedApplicationsConfiguredStack(): void
    {
        self::assertSame(
            [NotFoundException::class, NotAllowedException::class, ServiceUnavailableException::class],
            app(GlobalErrorResolver::class)->exceptions(),
        );
    }

    /**
     * Replace Laravel's maintenance middleware with the application's own.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    protected function defineEnvironment(mixed $app): void
    {
        parent::defineEnvironment($app);

        assert($app instanceof Application);

        $app->afterResolving(Kernel::class, static function (HttpKernel $kernel): void {
            $kernel->setGlobalMiddleware((new Middleware)->replace(FrameworkMaintenance::class, PreventRequestsDuringUpgrade::class)->getGlobalMiddleware());
        });
    }

    /**
     * Build the resolver over a kernel holding the given global stack.
     *
     * @param  list<string>  $stack
     * @param  \SineMacula\ApiToolkit\Exceptions\ExceptionMap|null  $map
     * @return \SineMacula\ApiToolkit\OpenApi\Resolution\GlobalErrorResolver
     */
    private function resolver(array $stack, ?ExceptionMap $map = null): GlobalErrorResolver
    {
        $kernel = app(Kernel::class);

        assert($kernel instanceof HttpKernel);

        $kernel->setGlobalMiddleware($stack);

        return new GlobalErrorResolver($map ?? ExceptionMap::defaults(), $kernel);
    }
}
