<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\OpenApi\Attributes;

/**
 * Declare an outgoing webhook the application sends, exported under the
 * document's webhooks by name.
 *
 * The payload names a class, a list of classes or an inline JSON Schema; each
 * class must be a registered resource or a DefinesSchema, and several form a
 * `oneOf`. The summary is always exported; the id only while operation ids are
 * on. The toolkit only documents the webhook and never sends it.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Webhook
{
    /** The grammar of a name, which never reads as a path, a handler or a list index */
    private const string NAME_PATTERN = '/^(?!\d+$)[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/D';

    /** The message for a name outside the grammar */
    private const string NAME_MESSAGE = 'A webhook name must start with a letter or digit, hold only letters, digits, dots, underscores and hyphens, be at most 255'
        . ' characters and not be only digits, [%s] given';

    /** The message for a payload that is neither a class, a list of classes nor a schema */
    private const string PAYLOAD_MESSAGE = 'A webhook payload must name a class, a list of classes or an inline schema';

    /**
     * Create a new webhook directive.
     *
     * @param  string  $name
     * @param  array<array-key, mixed>|string  $payload
     * @param  string|null  $summary
     * @param  string|null  $id
     * @param  string|null  $since
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(

        /** The name the webhook is exported and versioned under. */
        public string $name,

        /** The class, list of classes or inline schema the request body carries. */
        public array|string $payload,

        /** The title of the webhook. */
        public ?string $summary = null,

        /** The operationId replacing the name. */
        public ?string $id = null,

        /** The first API version that sends the webhook. */
        public ?string $since = null,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf(self::NAME_MESSAGE, $name));
        }

        if (!self::isPayload($payload)) {
            throw new \InvalidArgumentException(self::PAYLOAD_MESSAGE);
        }

        foreach (['summary' => $summary, 'id' => $id, 'since' => $since] as $field => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException(sprintf('A webhook %s must not be empty', $field));
            }
        }
    }

    /**
     * List the classes the payload names, or null for an inline schema.
     *
     * @return non-empty-list<string>|null
     */
    public function classes(): ?array
    {
        if (is_string($this->payload)) {
            return [$this->payload];
        }

        /** @var non-empty-list<string>|null */
        return array_is_list($this->payload) ? $this->payload : null;
    }

    /**
     * Determine whether the payload is a class name, a non-empty list of class
     * names or an inline schema.
     *
     * @param  array<array-key, mixed>|string  $payload
     * @return bool
     */
    private static function isPayload(array|string $payload): bool
    {
        if (is_string($payload)) {
            return $payload !== '';
        }

        return $payload !== [] && (!array_is_list($payload) || array_filter($payload, static fn (mixed $class): bool => !is_string($class) || $class === '') === []);
    }
}
