<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Resolution;

use Illuminate\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use SineMacula\ApiToolkit\OpenApi\Attributes\RequestSchema;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldDefaults;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldDescriptions;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldExamples;
use SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator;
use SineMacula\ApiToolkit\Services\Contracts\DefinesInputSchema;

/**
 * Resolves the request body a write action documents from its rules source.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RequestBodyResolver
{
    /** The media type a body with no binary field is served under */
    private const string MEDIA_JSON = 'application/json';

    /** The media type a body carrying a binary field is served under */
    private const string MEDIA_MULTIPART = 'multipart/form-data';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\RulesToSchemaTranslator  $translator
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldExamples  $examples
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldDefaults  $defaults
     * @param  \SineMacula\ApiToolkit\OpenApi\Schema\FieldDescriptions  $descriptions
     */
    public function __construct(

        /** The translator turning a rules array into a schema fragment. */
        private RulesToSchemaTranslator $translator,

        /** The writer of the example values the rules source gives its fields. */
        private FieldExamples $examples = new FieldExamples,

        /** The writer of the values a payload's omitted fields take. */
        private FieldDefaults $defaults = new FieldDefaults,

        /** The writer of the descriptions the rules source gives its fields. */
        private FieldDescriptions $descriptions = new FieldDescriptions,
    ) {}

    /**
     * Resolve the request body object for the action, if it documents one.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return array<string, mixed>|null
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \LogicException
     */
    public function resolve(?string $controllerClass, string $action): ?array
    {
        $source = $this->sourceFor($controllerClass, $action);
        $schema = $source === null ? [] : $this->schemaFor($source);

        if (($schema['properties'] ?? []) === []) {
            return null;
        }

        $media = $this->isBinary($schema) ? self::MEDIA_MULTIPART : self::MEDIA_JSON;
        $body  = ['content' => [$media => ['schema' => $schema]]];

        return $this->demandsBody($schema) ? ['required' => true, ...$body] : $body;
    }

    /**
     * Translate the source's rules into the body schema, carrying the examples
     * and descriptions the source gives its fields and the defaults its omitted
     * fields take, or none when it has no rules.
     *
     * @param  string  $source
     * @return array<array-key, mixed>
     *
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\ExampleDeclarationException
     * @throws \SineMacula\ApiToolkit\OpenApi\Exceptions\FieldDocumentationException
     * @throws \LogicException
     */
    private function schemaFor(string $source): array
    {
        $rules = $this->rulesFromSource($source);

        if ($rules === null) {
            return [];
        }

        $schema = $this->examples->apply($this->translator->translate($rules, $source), $source);

        return $this->descriptions->apply($this->defaults->apply($schema, $source), $source);
    }

    /**
     * Determine whether the schema refuses an empty body.
     *
     * An empty body takes a condition's else branch when its if requires a
     * field, and its then branch otherwise.
     *
     * @param  array<array-key, mixed>  $schema
     * @return bool
     */
    private function demandsBody(array $schema): bool
    {
        if (($schema['required'] ?? []) !== []) {
            return true;
        }

        /** @var list<array<array-key, mixed>> $anyOf */
        $anyOf = $schema['anyOf'] ?? [];

        /** @var list<array<array-key, mixed>> $allOf */
        $allOf = $schema['allOf'] ?? [];

        /** @var array{required?: list<string>} $condition */
        $condition = $schema['if'] ?? [];

        /** @var array<array-key, mixed> $branch */
        $branch = $schema[($condition['required'] ?? []) === [] ? 'then' : 'else'] ?? [];

        return ($anyOf !== [] && array_filter($anyOf, fn (array $branch): bool => !$this->demandsBody($branch)) === [])
            || array_filter($allOf, $this->demandsBody(...)) !== []
            || ($branch !== [] && $this->demandsBody($branch));
    }

    /**
     * Discover the action's rules source.
     *
     * @param  class-string|null  $controllerClass
     * @param  string  $action
     * @return string|null
     */
    private function sourceFor(?string $controllerClass, string $action): ?string
    {
        if ($controllerClass === null || !method_exists($controllerClass, $action)) {
            return null;
        }

        return $this->attributeSource($controllerClass, $action)
            ?? $this->parameterSource($controllerClass, $action);
    }

    /**
     * Read the rules-source class named by a #[RequestSchema] on the action.
     *
     * @param  class-string  $controllerClass
     * @param  string  $action
     * @return string|null
     */
    private function attributeSource(string $controllerClass, string $action): ?string
    {
        $attributes = (new \ReflectionMethod($controllerClass, $action))->getAttributes(RequestSchema::class);

        return $attributes === [] ? null : $attributes[0]->newInstance()->schema;
    }

    /**
     * Find the first action parameter type-hinting a rules source.
     *
     * @param  class-string  $controllerClass
     * @param  string  $action
     * @return string|null
     */
    private function parameterSource(string $controllerClass, string $action): ?string
    {
        foreach ((new \ReflectionMethod($controllerClass, $action))->getParameters() as $parameter) {

            $type = $parameter->getType();

            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();

            if ($this->isRulesSource($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Determine whether the class is a self-describing input or a FormRequest.
     *
     * @param  string  $class
     * @return bool
     */
    private function isRulesSource(string $class): bool
    {
        return is_subclass_of($class, DefinesInputSchema::class)
            || is_subclass_of($class, FormRequest::class);
    }

    /**
     * Read the rules array from the source.
     *
     * A rules() that reaches for the live request throws, so it yields no body.
     *
     * @param  string  $source
     * @return array<array-key, mixed>|null
     */
    private function rulesFromSource(string $source): ?array
    {
        try {
            $rules = $this->extractRules($source);
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown
            return null;
        }

        return is_array($rules) && $rules !== [] ? $rules : null;
    }

    /**
     * Extract the raw rules value from the source.
     *
     * @param  string  $source
     * @return mixed
     */
    private function extractRules(string $source): mixed
    {
        if (is_subclass_of($source, DefinesInputSchema::class)) {
            return $source::rules();
        }

        if (is_subclass_of($source, FormRequest::class)) {
            return $this->formRequestRules($source);
        }

        return null;
    }

    /**
     * Read a FormRequest's rules through a plainly constructed instance,
     * injecting what rules() asks for as the request does.
     *
     * @param  class-string<\Illuminate\Foundation\Http\FormRequest>  $source
     * @return mixed
     */
    private function formRequestRules(string $source): mixed
    {
        return method_exists($source, 'rules') ? Container::getInstance()->call([new $source, 'rules']) : null;
    }

    /**
     * Determine whether the schema carries a binary-format field at any depth.
     *
     * @param  array<array-key, mixed>  $schema
     * @return bool
     */
    private function isBinary(array $schema): bool
    {
        if (($schema['format'] ?? null) === 'binary') {
            return true;
        }

        foreach ($schema as $value) {
            if (is_array($value) && $this->isBinary($value)) {
                return true;
            }
        }

        return false;
    }
}
