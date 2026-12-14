<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Support;

use SineMacula\ApiToolkit\Config\HttpSettings;
use SineMacula\ApiToolkit\Config\LifecycleSettings;
use SineMacula\ApiToolkit\Config\OpenApiExtensionSettings;
use SineMacula\ApiToolkit\Config\OpenApiGuideSettings;
use SineMacula\ApiToolkit\Config\OpenApiSettings;
use SineMacula\ApiToolkit\Config\OpenApiWebhookSettings;
use SineMacula\ApiToolkit\Config\QuerySettings;
use SineMacula\ApiToolkit\Config\ResourceSettings;
use SineMacula\ApiToolkit\Config\VersioningSettings;
use SineMacula\ApiToolkit\Enums\ErrorCode;
use SineMacula\ApiToolkit\Enums\FlushStrategy;
use SineMacula\ApiToolkit\Enums\LetterCase;
use SineMacula\ApiToolkit\Enums\MiddlewareScope;
use SineMacula\ApiToolkit\Enums\OperationOrder;
use SineMacula\ApiToolkit\Enums\RenderStrategy;
use SineMacula\ApiToolkit\Http\Middleware\ThrottleRequests;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\GeneratedGuide;
use Tests\Fixtures\Models\Post;
use Tests\Fixtures\Models\User;
use Tests\Fixtures\Resources\PostResource;
use Tests\Fixtures\Resources\UserResource;

/**
 * Every toolkit setting with a value it accepts, the value that reads as, a
 * value it refuses and the message the refusal carries.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class SettingCases
{
    /** @var string What a boolean setting accepts */
    private const string BOOLEAN = 'a boolean, or one of 1, 0, true, false, on, off, yes, no';

    /** @var string What a cap setting accepts */
    private const string CAP = 'an integer of at least 0, or null';

    /** @var string What a list setting accepts */
    private const string LIST = 'a list of non-empty strings';

    /**
     * Provide the cases of the settings the given class reads.
     *
     * @param  class-string  $settings
     * @return iterable<string, array{string, \Closure(): mixed, mixed, mixed, mixed, string}>
     */
    public static function of(string $settings): iterable
    {
        foreach (self::all() as $name => [$class, $key, $read, $accepted, $expected, $refused, $message]) {
            if ($class !== $settings) {
                continue;
            }

            yield $name => [$key, $read, $accepted, $expected, $refused, $message];
        }
    }

    /**
     * Provide the case of every setting, with the class that reads it.
     *
     * @return iterable<string, array{class-string, string, \Closure(): mixed, mixed, mixed, mixed, string}>
     */
    public static function all(): iterable
    {
        yield 'cache prefix' => [
            LifecycleSettings::class,
            'cache.prefix',
            LifecycleSettings::cachePrefix(...),
            'app',
            'app',
            '',
            self::refused('cache.prefix', 'a non-empty string', '\'\''),
        ];

        yield 'metadata lifetime' => [
            LifecycleSettings::class,
            'cache.metadata_ttl',
            LifecycleSettings::metadataTtl(...),
            '1',
            1,
            0,
            self::refused('cache.metadata_ttl', 'an integer of at least 1', '0'),
        ];

        yield 'cache retry' => [
            LifecycleSettings::class,
            'cache.retry_after',
            LifecycleSettings::cacheRetryAfter(...),
            '45',
            45,
            -1,
            self::refused('cache.retry_after', 'an integer of at least 0', '-1'),
        ];

        yield 'render strategy' => [
            HttpSettings::class,
            'exceptions.render_strategy',
            HttpSettings::renderStrategy(...),
            'json_when_expected',
            RenderStrategy::JSON_WHEN_EXPECTED,
            'json-when-expected',
            self::refused('exceptions.render_strategy', 'one of always_json, json_when_expected, auto', '\'json-when-expected\''),
        ];

        yield 'render strategy not a string' => [
            HttpSettings::class,
            'exceptions.render_strategy',
            HttpSettings::renderStrategy(...),
            'auto',
            RenderStrategy::AUTO,
            1,
            self::refused('exceptions.render_strategy', 'one of always_json, json_when_expected, auto', '1'),
        ];

        yield 'debug info' => [
            HttpSettings::class,
            'exceptions.include_debug_info',
            HttpSettings::shouldIncludeDebugInfo(...),
            'off',
            false,
            'maybe',
            self::refused('exceptions.include_debug_info', self::BOOLEAN . ', or null', '\'maybe\''),
        ];

        yield 'exception map' => [
            HttpSettings::class,
            'exceptions.map',
            HttpSettings::exceptionMap(...),
            ['A' => 'B', 'C' => 'D'],
            ['A' => 'B', 'C' => 'D'],
            'none',
            self::refused('exceptions.map', 'an array', '\'none\''),
        ];

        yield 'morph mapping' => [
            ResourceSettings::class,
            'resources.enable_dynamic_morph_mapping',
            ResourceSettings::shouldMapMorphTypes(...),
            'yes',
            true,
            'enabled',
            self::refused('resources.enable_dynamic_morph_mapping', self::BOOLEAN, '\'enabled\''),
        ];

        yield 'paths' => [
            ResourceSettings::class,
            'resources.paths',
            ResourceSettings::paths(...),
            ['app/Http/Resources'],
            ['app/Http/Resources'],
            false,
            self::refused('resources.paths', self::LIST . ', or null', 'false'),
        ];

        yield 'resource map' => [
            ResourceSettings::class,
            'resources.resource_map',
            ResourceSettings::resourceMap(...),
            [User::class => UserResource::class, Post::class => PostResource::class],
            [User::class => UserResource::class, Post::class => PostResource::class],
            [User::class => 5],
            self::refused('resources.resource_map', 'a map of model classes to resource classes', '5'),
        ];

        yield 'validate schemas' => [
            ResourceSettings::class,
            'resources.validate_schemas',
            ResourceSettings::shouldValidateSchemas(...),
            '0',
            false,
            '',
            self::refused('resources.validate_schemas', self::BOOLEAN, '\'\''),
        ];

        yield 'fixed fields' => [
            ResourceSettings::class,
            'resources.fixed_fields',
            ResourceSettings::fixedFields(...),
            ['id', '_type'],
            ['id', '_type'],
            ['id' => 'id'],
            self::refused('resources.fixed_fields', self::LIST, 'array'),
        ];

        yield 'sensitive columns' => [
            ResourceSettings::class,
            'resources.sensitive_columns',
            ResourceSettings::sensitiveColumns(...),
            ['secret'],
            ['secret'],
            [''],
            self::refused('resources.sensitive_columns.0', 'a non-empty string', '\'\''),
        ];

        yield 'narrow columns' => [
            ResourceSettings::class,
            'resources.narrow_columns',
            ResourceSettings::shouldNarrowColumns(...),
            'off',
            false,
            'narrow',
            self::refused('resources.narrow_columns', self::BOOLEAN, '\'narrow\''),
        ];

        yield 'relation limit' => [
            ResourceSettings::class,
            'resources.relation_limit',
            ResourceSettings::relationLimit(...),
            null,
            0,
            -1,
            self::refused('resources.relation_limit', self::CAP, '-1'),
        ];

        yield 'pure enum case' => [
            HttpSettings::class,
            'enums.pure_case',
            HttpSettings::pureEnumCase(...),
            'upper',
            LetterCase::UPPER,
            'UPPER',
            self::refused('enums.pure_case', 'one of lower, upper', '\'UPPER\''),
        ];

        yield 'pure enum case not a string' => [
            HttpSettings::class,
            'enums.pure_case',
            HttpSettings::pureEnumCase(...),
            'lower',
            LetterCase::LOWER,
            true,
            self::refused('enums.pure_case', 'one of lower, upper', 'true'),
        ];

        yield 'output' => [
            OpenApiSettings::class,
            'openapi.output',
            OpenApiSettings::output(...),
            '/tmp/openapi.json',
            '/tmp/openapi.json',
            null,
            self::refused('openapi.output', 'a non-empty string', 'null'),
        ];

        yield 'docs path' => [
            OpenApiSettings::class,
            'openapi.docs_path',
            OpenApiSettings::docsPath(...),
            'docs',
            'docs',
            42,
            self::refused('openapi.docs_path', 'a non-empty string', '42'),
        ];

        yield 'default audience' => [
            OpenApiSettings::class,
            'openapi.default_audience',
            OpenApiSettings::defaultAudience(...),
            'partner',
            'partner',
            '',
            self::refused('openapi.default_audience', 'a non-empty string', '\'\''),
        ];

        yield 'info' => [
            OpenApiSettings::class,
            'openapi.info',
            OpenApiSettings::info(...),
            ['title' => 'API', 'version' => '2.0', 'summary' => 'Orders and invoices', 'description' => 'The ordering API.'],
            ['title' => 'API', 'version' => '2.0', 'summary' => 'Orders and invoices', 'description' => 'The ordering API.'],
            ['title' => 3],
            self::refused('openapi.info.title', 'a non-empty string', '3'),
        ];

        yield 'info extensions' => [
            OpenApiExtensionSettings::class,
            'openapi.info_extensions',
            OpenApiExtensionSettings::infoExtensions(...),
            ['x-logo' => ['url' => '/logo.png']],
            ['x-logo' => ['url' => '/logo.png']],
            ['logo' => 'x'],
            self::refused('openapi.info_extensions', 'a map keyed by extension names starting with x-', '\'logo\''),
        ];

        yield 'servers' => [
            OpenApiSettings::class,
            'openapi.servers',
            OpenApiSettings::servers(...),
            [['url' => 'https://api.example.com']],
            [['url' => 'https://api.example.com']],
            'https://api.example.com',
            self::refused('openapi.servers', 'an array', '\'https://api.example.com\''),
        ];

        yield 'operation ids' => [
            OpenApiSettings::class,
            'openapi.operation_ids',
            OpenApiSettings::shouldExportOperationIds(...),
            'on',
            true,
            'sometimes',
            self::refused('openapi.operation_ids', self::BOOLEAN, '\'sometimes\''),
        ];

        yield 'operation order' => [
            OpenApiSettings::class,
            'openapi.operation_order',
            OpenApiSettings::operationOrder(...),
            'resource',
            OperationOrder::RESOURCE,
            'alphabetical',
            self::refused('openapi.operation_order', 'one of registration, resource', '\'alphabetical\''),
        ];

        yield 'operation order not a string' => [
            OpenApiSettings::class,
            'openapi.operation_order',
            OpenApiSettings::operationOrder(...),
            'registration',
            OperationOrder::REGISTRATION,
            true,
            self::refused('openapi.operation_order', 'one of registration, resource', 'true'),
        ];

        yield 'tags' => [
            OpenApiSettings::class,
            'openapi.tags',
            OpenApiSettings::tags(...),
            ['Users'],
            ['Users'],
            'Users',
            self::refused('openapi.tags', self::LIST, '\'Users\''),
        ];

        yield 'tag namespaces' => [
            OpenApiSettings::class,
            'openapi.tag_namespaces',
            OpenApiSettings::tagNamespaces(...),
            ['App\Billing' => 'Billing'],
            ['App\Billing\\' => 'Billing'],
            ['App\Billing' => ''],
            self::refused('openapi.tag_namespaces.App\Billing', 'a non-empty string', '\'\''),
        ];

        yield 'tag groups' => [
            OpenApiSettings::class,
            'openapi.tag_groups',
            OpenApiSettings::tagGroups(...),
            ['Billing' => ['Orders']],
            ['Billing' => ['Orders']],
            ['Billing' => ['Orders'], 'Catalogue' => ['Orders']],
            self::refused('openapi.tag_groups.Catalogue.0', 'a tag not already listed by the Billing group', '\'Orders\''),
        ];

        yield 'tag extensions' => [
            OpenApiExtensionSettings::class,
            'openapi.tag_extensions',
            OpenApiExtensionSettings::tagExtensions(...),
            ['Users' => ['x-displayName' => 'People']],
            ['Users' => ['x-displayName' => 'People']],
            ['Users' => ['x-weight' => NAN]],
            self::refused('openapi.tag_extensions.Users.x-weight', 'plain JSON data: null, scalars, arrays and stdClass objects JSON can encode', 'NAN'),
        ];

        yield 'default tag group' => [
            OpenApiSettings::class,
            'openapi.default_tag_group',
            OpenApiSettings::defaultTagGroup(...),
            'General',
            'General',
            [],
            self::refused('openapi.default_tag_group', 'a non-empty string', 'array'),
        ];

        yield 'error codes' => [
            OpenApiExtensionSettings::class,
            'openapi.error_codes',
            OpenApiExtensionSettings::shouldExportErrorCodes(...),
            'on',
            true,
            'sometimes',
            self::refused('openapi.error_codes', self::BOOLEAN, '\'sometimes\''),
        ];

        yield 'error code groups' => [
            OpenApiExtensionSettings::class,
            'openapi.error_code_groups',
            OpenApiExtensionSettings::errorCodeGroups(...),
            [],
            [],
            [ErrorCode::class => 'Billing'],
            self::refused('openapi.error_code_groups.' . ErrorCode::class, 'a group in api-toolkit.openapi.tag_groups', '\'Billing\''),
        ];

        yield 'api versions' => [
            OpenApiExtensionSettings::class,
            'openapi.api_versions',
            OpenApiExtensionSettings::shouldExportApiVersions(...),
            'on',
            true,
            'sometimes',
            self::refused('openapi.api_versions', self::BOOLEAN, '\'sometimes\''),
        ];

        yield 'audiences' => [
            OpenApiSettings::class,
            'openapi.audiences',
            OpenApiSettings::audiences(...),
            ['public' => [], 'partner' => ['posture' => 'allowlist', 'servers' => []]],
            ['public' => [], 'partner' => ['posture' => 'allowlist', 'servers' => []]],
            ['partner' => ['posture' => 'allow_list']],
            self::refused('openapi.audiences.partner.posture', 'one of allowlist, blocklist', '\'allow_list\''),
        ];

        yield 'security drivers' => [
            OpenApiSettings::class,
            'openapi.security.drivers',
            OpenApiSettings::securityDrivers(...),
            ['a' => ['name' => 'aAuth', 'definition' => []], 'b' => ['name' => 'bAuth', 'definition' => []]],
            ['a' => ['name' => 'aAuth', 'definition' => []], 'b' => ['name' => 'bAuth', 'definition' => []]],
            ['passport' => ['name' => '', 'definition' => []]],
            self::refused('openapi.security.drivers.passport', 'an array with a non-empty string name and an array definition', 'array'),
        ];

        yield 'excluded namespaces' => [
            OpenApiSettings::class,
            'openapi.exclude.namespaces',
            OpenApiSettings::excludedNamespaces(...),
            ['App\Internal\\'],
            ['App\Internal\\'],
            [5],
            self::refused('openapi.exclude.namespaces.0', 'a non-empty string', '5'),
        ];

        yield 'exception namespaces' => [
            OpenApiSettings::class,
            'openapi.exception_namespaces',
            OpenApiSettings::exceptionNamespaces(...),
            [],
            [],
            'App',
            self::refused('openapi.exception_namespaces', self::LIST, '\'App\''),
        ];

        yield 'generated guides' => [
            OpenApiGuideSettings::class,
            'openapi.generated_guides',
            OpenApiGuideSettings::generatedGuides(...),
            ['query_surface', 'error_catalogue'],
            [GeneratedGuide::QUERY_SURFACE, GeneratedGuide::ERROR_CATALOGUE],
            ['errors'],
            self::refused('openapi.generated_guides.0', 'one of error_catalogue, enum_reference, query_surface', '\'errors\''),
        ];

        yield 'webhook classes' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.classes',
            OpenApiWebhookSettings::classes(...),
            [UserResource::class],
            [UserResource::class],
            [UserResource::class, UserResource::class],
            self::refused('openapi.webhooks.classes.1', 'a class not already listed', '\'' . UserResource::class . '\''),
        ];

        yield 'webhook headers' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.headers',
            OpenApiWebhookSettings::headers(...),
            ['Webhook-Signature' => ['description' => 'The signature.']],
            ['Webhook-Signature' => ['description' => 'The signature.', 'schema' => ['type' => 'string']]],
            ['Content-Type' => []],
            self::refused(
                'openapi.webhooks.headers',
                'a map keyed by header names of letters, digits, dots, underscores and hyphens, other than Accept, Content-Type and Authorization',
                '\'Content-Type\'',
            ),
        ];

        yield 'webhook envelope' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.envelope',
            OpenApiWebhookSettings::envelope(...),
            UserResource::class,
            UserResource::class,
            [],
            self::refused('openapi.webhooks.envelope', 'a string, or null', 'array'),
        ];

        yield 'webhook payload property' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.payload_property',
            OpenApiWebhookSettings::payloadProperty(...),
            'payload',
            'payload',
            '',
            self::refused('openapi.webhooks.payload_property', 'a non-empty string', '\'\''),
        ];

        yield 'webhook event property' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.event_property',
            OpenApiWebhookSettings::eventProperty(...),
            'type',
            'type',
            5,
            self::refused('openapi.webhooks.event_property', 'a string, or null', '5'),
        ];

        yield 'webhook responses' => [
            OpenApiWebhookSettings::class,
            'openapi.webhooks.responses',
            OpenApiWebhookSettings::responses(...),
            [200 => 'Accepted.', '4XX' => 'Refused.'],
            [200 => 'Accepted.', '4XX' => 'Refused.'],
            [],
            self::refused('openapi.webhooks.responses', 'a non-empty map keyed by statuses, ranges such as 2XX, or default', 'array'),
        ];

        yield 'parser alias' => [
            HttpSettings::class,
            'parser.alias',
            HttpSettings::parserAlias(...),
            'query',
            'query',
            '',
            self::refused('parser.alias', 'a non-empty string', '\'\''),
        ];

        yield 'parser middleware' => [
            HttpSettings::class,
            'parser.register_middleware',
            HttpSettings::shouldRegisterParserMiddleware(...),
            '1',
            true,
            'always',
            self::refused('parser.register_middleware', self::BOOLEAN, '\'always\''),
        ];

        yield 'page size ceiling' => [
            QuerySettings::class,
            'parser.max_limit',
            QuerySettings::maxLimit(...),
            '0',
            0,
            '-1',
            self::refused('parser.max_limit', self::CAP, '\'-1\''),
        ];

        yield 'default page size' => [
            QuerySettings::class,
            'parser.defaults.limit',
            QuerySettings::defaultLimit(...),
            ' 25 ',
            25,
            '0',
            self::refused('parser.defaults.limit', 'an integer of at least 1', '\'0\''),
        ];

        yield 'versioning' => [
            VersioningSettings::class,
            'versioning.enabled',
            VersioningSettings::isEnabled(...),
            'on',
            true,
            'enabled',
            self::refused('versioning.enabled', self::BOOLEAN, '\'enabled\''),
        ];

        yield 'version header' => [
            VersioningSettings::class,
            'versioning.header',
            VersioningSettings::header(...),
            'X-Api-Version',
            'X-Api-Version',
            'Api Version',
            self::refused('versioning.header', 'an HTTP header name', '\'Api Version\''),
        ];

        yield 'version header not a string' => [
            VersioningSettings::class,
            'versioning.header',
            VersioningSettings::header(...),
            'Api-Version',
            'Api-Version',
            false,
            self::refused('versioning.header', 'a non-empty string', 'false'),
        ];

        yield 'versioned group' => [
            VersioningSettings::class,
            'versioning.group',
            VersioningSettings::group(...),
            'partner',
            'partner',
            '',
            self::refused('versioning.group', 'a non-empty string', '\'\''),
        ];

        yield 'fallback version' => [
            VersioningSettings::class,
            'versioning.fallback',
            VersioningSettings::fallback(...),
            '',
            null,
            20260101,
            self::refused('versioning.fallback', 'a string, or null', '20260101'),
        ];

        yield 'versions' => [
            VersioningSettings::class,
            'versioning.versions',
            static fn (): ?string => VersioningSettings::registry()->find('2026-01-01')?->date,
            [['date' => '2026-01-01']],
            '2026-01-01',
            ['2026-01-01' => []],
            self::refused('versioning.versions', 'a list of versions, oldest first', 'array'),
        ];

        yield 'random order' => [
            QuerySettings::class,
            'repositories.allow_random_order',
            QuerySettings::canOrderRandomly(...),
            'no',
            false,
            'random',
            self::refused('repositories.allow_random_order', self::BOOLEAN, '\'random\''),
        ];

        yield 'query cost cap' => [
            QuerySettings::class,
            'query_cost.max_nodes',
            static fn (): int => QuerySettings::costCap('max_nodes'),
            '7',
            7,
            '8k',
            self::refused('query_cost.max_nodes', self::CAP, '\'8k\''),
        ];

        yield 'shortest word' => [
            QuerySettings::class,
            'search.min_word_length',
            QuerySettings::minWordLength(...),
            '4',
            4,
            2,
            self::refused('search.min_word_length', 'an integer of at least 3', '2'),
        ];

        yield 'longest term' => [
            QuerySettings::class,
            'search.max_length',
            QuerySettings::maxSearchLength(...),
            64,
            64,
            0,
            self::refused('search.max_length', 'an integer of at least 1', '0'),
        ];

        yield 'most words' => [
            QuerySettings::class,
            'search.max_words',
            QuerySettings::maxSearchWords(...),
            '4',
            4,
            '1e3',
            self::refused('search.max_words', 'an integer of at least 1', '\'1e3\''),
        ];

        yield 'index proof' => [
            QuerySettings::class,
            'search.index_proof_ttl',
            QuerySettings::indexProofTtl(...),
            0,
            0,
            '10.0',
            self::refused('search.index_proof_ttl', 'an integer of at least 0', '\'10.0\''),
        ];

        yield 'unverified connections' => [
            QuerySettings::class,
            'search.unverified_connections',
            QuerySettings::unverifiedConnections(...),
            ['sqlite'],
            ['sqlite'],
            'sqlite',
            self::refused('search.unverified_connections', self::LIST, '\'sqlite\''),
        ];

        yield 'chunk size' => [
            LifecycleSettings::class,
            'deferred_writes.chunk_size',
            LifecycleSettings::chunkSize(...),
            '700',
            700,
            0,
            self::refused('deferred_writes.chunk_size', 'an integer of at least 1', '0'),
        ];

        yield 'pool limit' => [
            LifecycleSettings::class,
            'deferred_writes.pool_limit',
            LifecycleSettings::poolLimit(...),
            900,
            900,
            'lots',
            self::refused('deferred_writes.pool_limit', 'an integer of at least 1', '\'lots\''),
        ];

        yield 'flush strategy' => [
            LifecycleSettings::class,
            'deferred_writes.on_failure',
            LifecycleSettings::flushStrategy(...),
            'throw',
            FlushStrategy::THROW,
            'Collect',
            self::refused('deferred_writes.on_failure', 'one of log, throw, collect', '\'Collect\''),
        ];

        yield 'transactional' => [
            LifecycleSettings::class,
            'deferred_writes.transactional',
            LifecycleSettings::isFlushTransactional(...),
            'true',
            true,
            'sometimes',
            self::refused('deferred_writes.transactional', self::BOOLEAN, '\'sometimes\''),
        ];

        yield 'rethrow' => [
            LifecycleSettings::class,
            'deferred_writes.rethrow_at_boundary',
            LifecycleSettings::shouldRethrowAtBoundary(...),
            0,
            false,
            2,
            self::refused('deferred_writes.rethrow_at_boundary', self::BOOLEAN, '2'),
        ];

        yield 'invalidate cache' => [
            LifecycleSettings::class,
            'deferred_writes.invalidate_query_cache',
            LifecycleSettings::shouldInvalidateQueryCache(...),
            1,
            true,
            [],
            self::refused('deferred_writes.invalidate_query_cache', self::BOOLEAN, 'array'),
        ];

        yield 'migrations' => [
            LifecycleSettings::class,
            'lifecycle.migrations',
            LifecycleSettings::shouldInvalidateOnMigrations(...),
            'off',
            false,
            null,
            self::refused('lifecycle.migrations', self::BOOLEAN, 'null'),
        ];

        yield 'correlation header' => [
            HttpSettings::class,
            'services.correlation_header',
            HttpSettings::correlationHeader(...),
            '',
            null,
            5,
            self::refused('services.correlation_header', 'a string, or null', '5'),
        ];

        yield 'notification logging' => [
            LifecycleSettings::class,
            'notifications.enable_logging',
            LifecycleSettings::shouldLogNotifications(...),
            'no',
            false,
            'disabled',
            self::refused('notifications.enable_logging', self::BOOLEAN, '\'disabled\''),
        ];

        yield 'excluded notifications' => [
            LifecycleSettings::class,
            'notifications.excluded_classes',
            LifecycleSettings::excludedNotifications(...),
            ['App\Welcome'],
            ['App\Welcome'],
            [null],
            self::refused('notifications.excluded_classes.0', 'a non-empty string', 'null'),
        ];

        yield 'log channel' => [
            LifecycleSettings::class,
            'notifications.log_channel',
            LifecycleSettings::notificationLogChannel(...),
            'audit',
            'audit',
            [],
            self::refused('notifications.log_channel', 'a string, or null', 'array'),
        ];

        yield 'maintenance swap' => [
            HttpSettings::class,
            'middleware.maintenance_mode_swap.enabled',
            HttpSettings::shouldSwapMaintenanceMode(...),
            'on',
            true,
            'swap',
            self::refused('middleware.maintenance_mode_swap.enabled', self::BOOLEAN, '\'swap\''),
        ];

        yield 'pretty print' => [
            HttpSettings::class,
            'middleware.json_pretty_print.enabled',
            HttpSettings::shouldPrettyPrintJson(...),
            'off',
            false,
            'pretty',
            self::refused('middleware.json_pretty_print.enabled', self::BOOLEAN, '\'pretty\''),
        ];

        yield 'pretty print scope' => [
            HttpSettings::class,
            'middleware.json_pretty_print.scope',
            HttpSettings::jsonPrettyPrintScope(...),
            'api',
            MiddlewareScope::API,
            'API',
            self::refused('middleware.json_pretty_print.scope', 'one of global, api', '\'API\''),
        ];

        yield 'throttle' => [
            HttpSettings::class,
            'middleware.throttle.enabled',
            HttpSettings::shouldRegisterThrottle(...),
            'yes',
            true,
            'throttle',
            self::refused('middleware.throttle.enabled', self::BOOLEAN, '\'throttle\''),
        ];

        yield 'throttle class' => [
            HttpSettings::class,
            'middleware.throttle.class',
            HttpSettings::throttleClass(...),
            ThrottleRequests::class,
            ThrottleRequests::class,
            false,
            self::refused('middleware.throttle.class', 'a string, or null', 'false'),
        ];

        yield 'idempotency store' => [
            HttpSettings::class,
            'idempotency.store',
            HttpSettings::idempotencyStore(...),
            'redis',
            'redis',
            ['redis'],
            self::refused('idempotency.store', 'a string, or null', 'array'),
        ];

        yield 'idempotency ttl' => [
            HttpSettings::class,
            'idempotency.ttl',
            HttpSettings::idempotencyTtl(...),
            '3600',
            3600,
            '0',
            self::refused('idempotency.ttl', 'an integer of at least 1', '\'0\''),
        ];

        yield 'idempotency lock timeout' => [
            HttpSettings::class,
            'idempotency.lock_timeout',
            HttpSettings::idempotencyLockTimeout(...),
            '30',
            30,
            0,
            self::refused('idempotency.lock_timeout', 'an integer of at least 1', '0'),
        ];

        yield 'idempotency replayed headers' => [
            HttpSettings::class,
            'idempotency.replayed_headers',
            HttpSettings::idempotencyReplayedHeaders(...),
            ['Location', 'ETag'],
            ['Location', 'ETag'],
            ['Location', 'set-cookie'],
            self::refused('idempotency.replayed_headers.1', 'a header name other than Set-Cookie', '\'set-cookie\''),
        ];

        yield 'idempotency encrypt' => [
            HttpSettings::class,
            'idempotency.encrypt',
            HttpSettings::shouldEncryptIdempotentResponses(...),
            'on',
            true,
            'encrypted',
            self::refused('idempotency.encrypt', self::BOOLEAN, '\'encrypted\''),
        ];

        yield 'maintenance exceptions' => [
            HttpSettings::class,
            'maintenance_mode.except',
            HttpSettings::maintenanceExcept(...),
            ['/health'],
            ['/health'],
            '/health',
            self::refused('maintenance_mode.except', self::LIST, '\'/health\''),
        ];
    }

    /**
     * Build the message refusing a value of the given setting.
     *
     * @param  string  $key
     * @param  string  $expectation
     * @param  string  $given
     * @return string
     */
    private static function refused(string $key, string $expectation, string $given): string
    {
        return sprintf('The api-toolkit.%s setting must be %s; [%s] given.', $key, $expectation, $given);
    }
}
