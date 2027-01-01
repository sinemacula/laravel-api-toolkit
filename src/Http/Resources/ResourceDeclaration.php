<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use SineMacula\ApiToolkit\Attributes\ForModel;
use SineMacula\ApiToolkit\Contracts\ApiResourceInterface;

/**
 * Reads what a discovered class declares as a resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class ResourceDeclaration
{
    /** @var list<\SineMacula\ApiToolkit\Attributes\ForModel> */
    private array $models;

    /**
     * Create a new resource declaration instance.
     *
     * @param  class-string  $class
     */
    public function __construct(

        /** The discovered class */
        public string $class,
    ) {
        $this->models = array_map(
            static fn (\ReflectionAttribute $attribute): ForModel => $attribute->newInstance(),
            (new \ReflectionClass($class))->getAttributes(ForModel::class),
        );
    }

    /**
     * Determine whether the class is an instantiable API resource with a
     * resource type.
     *
     * @return bool
     *
     * @phpstan-assert-if-true class-string<\SineMacula\ApiToolkit\Contracts\ApiResourceInterface> $this->class
     */
    public function isResource(): bool
    {
        $reflection = new \ReflectionClass($this->class);

        if (!$reflection->isInstantiable() || !$reflection->implementsInterface(ApiResourceInterface::class)) {
            return false;
        }

        try {
            $this->class::getResourceType();
        } catch (\LogicException) {
            return false;
        }

        return true;
    }

    /**
     * List the models the class claims to be the canonical resource of.
     *
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function canonicalModels(): array
    {
        return $this->modelsDeclared(true);
    }

    /**
     * List the models the class is an additional resource of, warning of each
     * it cannot present.
     *
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function additionalModels(): array
    {
        $models = [];

        foreach ($this->modelsDeclared(false) as $model) {

            $diagnosis = $this->diagnose($model) ?? $this->diagnoseModel($model);

            if ($diagnosis !== null) {
                Log::warning($diagnosis);
                continue;
            }

            $models[] = $model;
        }

        return $models;
    }

    /**
     * Diagnose the class's binding to a model, returning the rejection message
     * or null.
     *
     * @param  string  $model
     * @return string|null
     */
    public function diagnose(string $model): ?string
    {
        if (!$this->isResource()) {
            return sprintf('Resource discovery skipped [%s]: it declares a model binding but is not an instantiable API resource with a resource type.', $this->class);
        }

        if (!class_exists($model)) {
            return sprintf('Resource discovery skipped [%s]: its declared model [%s] does not exist.', $this->class, $model);
        }

        return null;
    }

    /**
     * Diagnose a declared class that is not an Eloquent model.
     *
     * A canonical binding needs no check here, as reading the map makes it.
     *
     * @param  string  $model
     * @return string|null
     */
    private function diagnoseModel(string $model): ?string
    {
        return is_subclass_of($model, Model::class)
            ? null
            : sprintf('Resource discovery skipped [%s]: its declared model [%s] is not an Eloquent model.', $this->class, $model);
    }

    /**
     * List the models declared as canonical, or as additional.
     *
     * @param  bool  $canonical
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    private function modelsDeclared(bool $canonical): array
    {
        return array_column(array_filter($this->models, static fn (ForModel $declared): bool => $declared->canonical === $canonical), 'model');
    }
}
