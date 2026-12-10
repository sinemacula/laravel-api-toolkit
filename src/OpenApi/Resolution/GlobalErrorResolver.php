<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use SineMacula\ApiToolkit\Exceptions\ExceptionMap;
use SineMacula\ApiToolkit\Exceptions\HttpException;
use SineMacula\ApiToolkit\Exceptions\MaintenanceModeException;
use SineMacula\ApiToolkit\Http\Middleware\PreventRequestsDuringMaintenance;
use Symfony\Component\HttpKernel\Exception\HttpException as SymfonyHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lists the ApiExceptions a request can get before it reaches an operation.
 *
 * These are the router's not-found and method-not-allowed refusals and the
 * refusal of the maintenance middleware in the global stack, each as the
 * handler renders it. Laravel's maintenance middleware is assumed to refuse
 * with its default 503.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class GlobalErrorResolver
{
    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\Exceptions\ExceptionMap  $map
     * @param  \Illuminate\Contracts\Http\Kernel  $kernel
     */
    public function __construct(

        /** The map of exceptions to the ApiException each renders as. */
        private ExceptionMap $map,

        /** The HTTP kernel holding the global middleware stack. */
        private Kernel $kernel,
    ) {}

    /**
     * Resolve the ApiException classes a request can get before it reaches an
     * operation.
     *
     * @return list<class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>>
     */
    public function exceptions(): array
    {
        $router      = [$this->map->targetFor(NotFoundHttpException::class), $this->map->targetFor(MethodNotAllowedHttpException::class)];
        $maintenance = $this->maintenanceException();

        return $maintenance === null ? $router : [...$router, $maintenance];
    }

    /**
     * Resolve the refusal of the first maintenance middleware in the global
     * stack, if any.
     *
     * @return class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>|null
     */
    private function maintenanceException(): ?string
    {
        $middleware = $this->kernel instanceof HttpKernel ? $this->kernel->getGlobalMiddleware() : [];

        foreach ($middleware as $entry) {

            if ($entry === PreventRequestsDuringMaintenance::class) {
                return MaintenanceModeException::class;
            }

            if (is_a($entry, FrameworkMaintenance::class, true)) {
                return $this->frameworkMaintenanceException();
            }
        }

        return null;
    }

    /**
     * Resolve what the handler renders Laravel's maintenance 503 as.
     *
     * @return class-string<\SineMacula\ApiToolkit\Exceptions\ApiException>|null
     */
    private function frameworkMaintenanceException(): ?string
    {
        $target = $this->map->targetFor(SymfonyHttpException::class);

        return $target === HttpException::class ? $this->map->targetForStatus(503) : $target;
    }
}
