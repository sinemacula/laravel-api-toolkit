<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Http\Concurrency\IfMatch;
use SineMacula\ApiToolkit\Services\Contracts\Actor;
use SineMacula\ApiToolkit\Services\Enums\ServiceSource;
use SineMacula\ApiToolkit\Versioning\ApiVersion;

/**
 * Immutable, queue-serialisable execution context for a service run.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class ServiceContext
{
    /** @var string The metadata key fromRequest() stores the client IP address under */
    public const string METADATA_IP = 'ip';

    /** @var string The metadata key fromRequest() stores the client user agent under */
    public const string METADATA_USER_AGENT = 'user_agent';

    /** @var string The metadata key fromRequest() stores the raw If-Match field under */
    public const string METADATA_IF_MATCH = 'if_match';

    /**
     * Constructor.
     *
     * @param  \SineMacula\ApiToolkit\Services\Contracts\Actor  $actor
     * @param  string  $correlationId
     * @param  \SineMacula\ApiToolkit\Services\Enums\ServiceSource  $source
     * @param  array<string, mixed>  $metadata
     * @param  string|null  $batchId
     * @param  string|null  $apiVersion
     */
    public function __construct(

        /** The actor that initiated the service action */
        public Actor $actor,

        /** Unique correlation id for this execution */
        public string $correlationId,

        /** The execution source (HTTP, QUEUE, CONSOLE, INTERNAL) */
        public ServiceSource $source,

        /** Captured ambient metadata supplied at the capture site */
        public array $metadata = [],

        /** The batch a queued run belongs to; set only on the worker */
        public ?string $batchId = null,

        /** The API version in effect where the context was captured, if any */
        public ?string $apiVersion = null,
    ) {}

    /**
     * Create a ServiceContext for the given actor.
     *
     * Defaults to an INTERNAL source and a generated UUID correlation id, and
     * records the API version in effect.
     *
     * @param  \SineMacula\ApiToolkit\Services\Contracts\Actor  $actor
     * @param  \SineMacula\ApiToolkit\Services\Enums\ServiceSource|null  $source
     * @param  array<string, mixed>  $metadata
     * @param  string|null  $correlationId
     * @return self
     */
    public static function for(Actor $actor, ?ServiceSource $source = null, array $metadata = [], ?string $correlationId = null): self
    {
        return new self(
            actor: $actor,
            correlationId: $correlationId ?? (string) Str::uuid(),
            source: $source               ?? ServiceSource::INTERNAL,
            metadata: $metadata,
            apiVersion: ApiVersion::find()?->date,
        );
    }

    /**
     * Create an HTTP ServiceContext for the given request and actor.
     *
     * The correlation header is used only when it is 1-128 printable ASCII
     * characters with no whitespace; otherwise one is generated.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \SineMacula\ApiToolkit\Services\Contracts\Actor  $actor
     * @param  array<string, mixed>  $metadata
     * @return self
     */
    public static function fromRequest(Request $request, Actor $actor, array $metadata = []): self
    {
        return self::for(
            actor: $actor,
            source: ServiceSource::HTTP,
            metadata: [
                self::METADATA_IP         => $request->ip(),
                self::METADATA_USER_AGENT => $request->userAgent(),
                self::METADATA_IF_MATCH   => IfMatch::headerValue($request),
                ...$metadata,
            ],
            correlationId: self::correlationIdFrom($request),
        );
    }

    /**
     * Return the request's correlation id, if the header carries a usable one.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    private static function correlationIdFrom(Request $request): ?string
    {
        $header = HttpSettings::correlationHeader();
        $value  = $header === null ? '' : trim((string) $request->headers->get($header));

        return preg_match('/^[\x21-\x7E]{1,128}$/', $value) === 1 ? $value : null;
    }
}
