<?php

declare(strict_types = 1);

use SineMacula\ApiToolkit\OpenApi\Resolution\DocumentableRouteFilter;

return [

    /*
    |---------------------------------------------------------------------------
    | Environment Variables
    |---------------------------------------------------------------------------
    |
    | Each setting read from the environment is named API_TOOLKIT_ followed by
    | its key, upper-cased with dots as underscores: deferred_writes.on_failure
    | is API_TOOLKIT_DEFERRED_WRITES_ON_FAILURE.
    |
    | A boolean also accepts 1, 0, on, off, yes and no, in any case, and an
    | integer a string of digits. Every setting is validated once the
    | application boots to serve requests or queue jobs, and when config:cache
    | or optimize builds the config cache: an invalid value, or a key the
    | toolkit does not read, fails naming the key.
    |
    */

    /*
    |---------------------------------------------------------------------------
    | Cache
    |---------------------------------------------------------------------------
    |
    | `prefix` namespaces the toolkit's cache keys.
    |
    | `metadata_ttl` is the seconds a cached schema metadata entry lives. An
    | expired entry is rebuilt on its next read, and on a store that expires
    | keys itself the entries a migration or api-toolkit:invalidate-metadata
    | retires age out.
    |
    | `retry_after` is the seconds a failing cache store is bypassed for, during
    | which metadata is computed uncached and reported once. 0 retries, and
    | reports, on every call.
    |
    */

    'cache' => [
        'prefix'       => 'api-toolkit',
        'metadata_ttl' => env('API_TOOLKIT_CACHE_METADATA_TTL', 86400),
        'retry_after'  => env('API_TOOLKIT_CACHE_RETRY_AFTER', 30),
    ],

    /*
    |---------------------------------------------------------------------------
    | Exceptions
    |---------------------------------------------------------------------------
    |
    | `render_strategy` decides when exceptions render as JSON:
    |   'always_json'        - always.
    |   'json_when_expected' - only when the request expects JSON.
    |   'auto'               - always, except a non-JSON request in debug mode,
    |                          which falls back to Laravel's rendering.
    |
    | `include_debug_info` adds the message, file, line and trace of the
    | underlying exception under `error.debug`. Null follows app.debug; keep it
    | false in production.
    |
    | `map` renders an exception as one of your ApiExceptions. A key naming a
    | built-in replaces it; any other key is matched before the first built-in
    | it extends, else after every built-in, and the first match wins. Laravel
    | converts these before rendering, so a key naming one is rejected; map the
    | exception it becomes:
    |   ModelNotFoundException, RecordNotFoundException,
    |   RecordsNotFoundException,
    |   BackedEnumCaseNotFoundException  - NotFoundHttpException
    |   RequestExceptionInterface        - BadRequestHttpException
    |   AuthorizationException           - AccessDeniedHttpException, or an
    |                                      HttpException with its status
    |   OriginMismatchException          - HttpException with 403
    |   TokenMismatchException           - HttpException with 419
    | An HttpException carrying only a status renders as the key its status
    | stands for, such as NotFoundHttpException for 404, unless a key names
    | HttpException or HttpExceptionInterface itself. The map drives the
    | OpenAPI error responses too. It does not affect reporting.
    |
    */

    'exceptions' => [

        'render_strategy' => env('API_TOOLKIT_EXCEPTIONS_RENDER_STRATEGY', 'auto'),

        'include_debug_info' => null,

        'map' => [
            // e.g. ThrottleRequestsException::class => QuotaException::class
        ],

    ],

    /*
    |---------------------------------------------------------------------------
    | Resources
    |---------------------------------------------------------------------------
    |
    | `enable_dynamic_morph_mapping` registers each resource's RESOURCE_TYPE as
    | its model's morph alias. The application's own aliases always win, and an
    | alias claimed by more than one model is registered for none.
    |
    | `paths` are scanned at boot for resources carrying the ForModel attribute.
    | Null scans the Http/Resources directory of the app and of each module; an
    | empty array disables discovery. Each listed path must be a directory. The
    | result is compiled by `php artisan optimize`, so rebuild or clear it after
    | changing the paths.
    |
    | `resource_map` holds explicit model to resource bindings. An entry wins
    | over a discovered binding, so use it to pick the canonical resource or to
    | bind one outside the scanned paths.
    |
    | `fixed_fields` are always present in resource responses.
    |
    */

    'resources' => [

        'enable_dynamic_morph_mapping' => env('API_TOOLKIT_RESOURCES_ENABLE_DYNAMIC_MORPH_MAPPING', true),

        'paths' => null,

        'resource_map' => [
            // e.g. User::class => UserResource::class
        ],

        // Validate every registered resource schema when booting to serve a
        // request. Defaults to on outside production, treating an unset
        // APP_ENV as production
        'validate_schemas' => env('API_TOOLKIT_RESOURCES_VALIDATE_SCHEMAS', env('APP_ENV', 'production') !== 'production'),

        'fixed_fields' => ['id', '_type'],

        // Columns schema validation refuses as filterable, sortable or
        // searchable, so a credential cannot be guessed one comparison at a
        // time
        'sensitive_columns' => [
            'password',
            'token',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'two_factor_confirmed_at',
            'email_verified_at',
        ],

        // Select only the columns the rendered fields need, at the root and in
        // each embedded relation, falling back to SELECT * when any field's
        // column reads are unknown. Declare them with needs() on a field over
        // an accessor or custom cast. Disable it if code reads attributes
        // outside the rendered fields
        'narrow_columns' => env('API_TOOLKIT_RESOURCES_NARROW_COLUMNS', true),

        // The most related records a to-many relation renders per parent when
        // it declares no limit(). A capped relation is listed in `_truncated`;
        // 0 or null leaves undeclared relations unbounded
        'relation_limit' => env('API_TOOLKIT_RESOURCES_RELATION_LIMIT', 25),

    ],

    /*
    |---------------------------------------------------------------------------
    | Enums
    |---------------------------------------------------------------------------
    |
    | `pure_case` is the letter case of a pure enum's values on the wire, in
    | responses, the exported document and input alike. The case name is put in
    | snake case first, so `lower` sends `case PasswordReset` as
    | `password_reset` and `upper` as `PASSWORD_RESET`. Input is matched
    | exactly, so any other spelling is refused. Backed enums send their value.
    |
    */

    'enums' => [

        'pure_case' => 'lower',

    ],

    /*
    |---------------------------------------------------------------------------
    | OpenAPI Exporter
    |---------------------------------------------------------------------------
    |
    | Used only by the `api-toolkit:export-openapi` and
    | `api-toolkit:docs:generate` commands and the `api-toolkit-docs` publish
    | tag; a request just validates these settings at boot.
    |
    | `output` is the path the document is written to when no `--output` option
    | is given.
    |
    | `docs_path` is the directory of Markdown section files assembled, in
    | filename order, into every audience's info.description. It is where the
    | `api-toolkit-docs` publish tag and `api-toolkit:docs:generate` write to;
    | while it does not exist no description is added. Its `operations/`,
    | `webhooks/`, `tags/`, `tag-groups/` and `schemas/` subdirectories, and
    | their `audiences/<name>/` counterparts, describe operations, webhooks,
    | tags, tag groups and resource schemas and never join info.description.
    | Its `examples/` subdirectory, and `audiences/<name>/examples/`, hold the
    | JSON files #[ResponseExample] names.
    |
    */

    'openapi' => [

        'output' => env('API_TOOLKIT_OPENAPI_OUTPUT', base_path('openapi.json')),

        'docs_path' => env('API_TOOLKIT_OPENAPI_DOCS_PATH', resource_path('api-docs')),

        // The reference guides `api-toolkit:docs:generate` writes into
        // `docs_path`, none by default: list `error_catalogue`,
        // `enum_reference` and/or `query_surface`. A guide left out is no
        // longer written, but its file is not deleted, so it still joins
        // info.description until removed
        'generated_guides' => [],

        // The audience exported without --audience or --all; must be declared
        // in `audiences`
        'default_audience' => env('API_TOOLKIT_OPENAPI_DEFAULT_AUDIENCE', 'public'),

        // The default info block (title, version, summary, description) for
        // every audience; an audience may override it per key
        'info' => [],

        // Specification extensions added to every audience's info, keyed by
        // names starting with x-, e.g. ['x-logo' => ['url' => '/logo.png']]. An
        // audience's own `info_extensions` replace these by name
        'info_extensions' => [],

        // OpenAPI Server Objects exported as the top-level servers, e.g.
        // ['url' => 'https://api.example.com', 'description' => 'Production'].
        // An audience's own `servers` list replaces this one
        'servers' => [],

        // Export an operationId on every operation: the action's #[Operation]
        // id, else the route name, else the controller and action, else the
        // method and path. Ids must be unique across every audience;
        // <docs_path>/operations/<id>.md becomes the operation's description
        'operation_ids' => false,

        // The order of the paths and their operations: 'registration' keeps the
        // route order; 'resource' places a path directly after the resource
        // path it nests under, /users/{user} after /users and
        // /users/{user}/posts after /users/{user}, and orders each path's
        // operations get, post, put, patch, delete, then any others
        'operation_order' => 'registration',

        // The order of the top-level tags list; tags not named follow in
        // natural, case-insensitive order. Each must be a tag some audience
        // uses. The list is exported once this, `tag_groups` or
        // `tag_extensions` is set, or a tags/ directory under <docs_path> holds
        // a file
        'tags' => [],

        // The tag of each controller action without a #[Tag] on it or its
        // controller, keyed by the namespace prefix the controller sits under,
        // e.g. ['App\Billing' => 'Billing']; the longest matching prefix wins
        'tag_namespaces' => [],

        // Tags grouped under a heading, keyed by group name, e.g.
        // ['Billing' => ['Orders', 'Invoices']], exported as x-tagGroups and as
        // each tag's parent in the tags list. Each tag sits in one group and
        // must be one some audience uses; tags no group lists form a trailing
        // group named by `default_tag_group`
        'tag_groups' => [],

        'default_tag_group' => 'Other',

        // List the error codes the operations document, and those a request can
        // get before reaching one, as the top-level x-error-codes
        'error_codes' => false,

        // The tag group of each error-code enum's codes in x-error-codes, e.g.
        // [BillingErrorCode::class => 'Billing']; ErrorCode::class stands for
        // the toolkit's own codes. Each must be a group in `tag_groups`; used
        // only while `error_codes` is on
        'error_code_groups' => [],

        // On a versioned export, add the version's lifecycle as
        // info.x-api-version-deprecated-at and info.x-api-version-sunset-at,
        // and list every published version as x-api-versions. Versioning itself
        // is unaffected
        'api_versions' => false,

        // Specification extensions added to a tag's object in the tags list,
        // keyed by tag name, e.g. ['Billing' => ['x-displayName' => 'Bills']].
        // Each must be a tag some audience uses
        'tag_extensions' => [],

        // The documents the exporter can produce, keyed by audience name. A
        // `blocklist` posture (the default) documents every route not excluded
        // with #[NotDocumentedIn]; an `allowlist` posture documents only routes
        // opted in with #[DocumentedIn] or ->documentedIn(). An audience may
        // also set its own `info`, `info_extensions` and `servers`. Routes
        // marked #[Undocumented] appear in no audience
        'audiences' => [
            'public' => [],
        ],

        // Operation security is read from each route's auth / auth:<guards>
        // middleware and mapped by guard driver to a security scheme; a route
        // without auth is documented as public
        'security' => [

            // Extra or replacement driver mappings, keyed by auth driver name,
            // each with a scheme `name` and an OpenAPI security scheme
            // `definition`. Built in: jwt, basic, sanctum, token, session. A
            // mapping keeping a built-in name replaces its definition, and
            // mappings sharing a name must share its definition
            'drivers' => [],

        ],

        // Routes whose handler lives under one of these namespace prefixes are
        // left out of every document. Setting it replaces the default list of
        // framework and first-party tooling namespaces
        'exclude' => [
            'namespaces' => DocumentableRouteFilter::DEFAULT_NAMESPACES,
        ],

        // Installed packages' namespaces, or namespaces within them, to scan
        // for ApiException subclasses declaring a CODE; the root composer.json
        // autoload.psr-4 namespaces are scanned automatically, its autoload-dev
        // ones are not
        'exception_namespaces' => [],

        // Outgoing webhooks, documented under the document's webhooks and never
        // sent by the toolkit
        'webhooks' => [

            // The classes carrying a #[Webhook], exported in this order
            'classes' => [],

            // Header parameters every webhook request carries, keyed by name,
            // each with an optional `description` and `schema` (a string by
            // default), e.g. ['Webhook-Signature' => ['description' => '...']]
            'headers' => [],

            // A DefinesSchema class whose object schema every webhook body
            // fills: its required payload property takes the payload
            'envelope' => null,

            // The envelope's required property each webhook's payload fills
            'payload_property' => 'data',

            // The envelope's required property pinned to each webhook's name,
            // e.g. 'type'; null pins none
            'event_property' => null,

            // The responses a receiver answers with, keyed by status, range or
            // default, each with its description; a #[Webhook]'s responses
            // replace it
            'responses' => [
                '2XX' => 'The receiver accepted the request.',
            ],

        ],

    ],

    /*
    |---------------------------------------------------------------------------
    | Query Parser
    |---------------------------------------------------------------------------
    |
    | `alias` is the container binding the parser is resolved by, and
    | `register_middleware` registers the middleware that parses each request.
    |
    */

    'parser' => [

        'alias' => 'api.query',

        'register_middleware' => env('API_TOOLKIT_PARSER_REGISTER_MIDDLEWARE', true),

        // The largest `limit` a client may request; a larger one is rejected
        // with a 422, not reduced. 0 or null disables it
        'max_limit' => env('API_TOOLKIT_PARSER_MAX_LIMIT', 100),

        'defaults' => [
            'limit' => env('API_TOOLKIT_PARSER_DEFAULTS_LIMIT', 50),
        ],

    ],

    /*
    |---------------------------------------------------------------------------
    | API Versioning
    |---------------------------------------------------------------------------
    |
    | `enabled` negotiates a dated API version on every route in the `group`
    | middleware group, read from the `header` request header. A request without
    | it uses the version a bound ResolvesPinnedApiVersion returns, then
    | `fallback`, and is refused with a 400 when neither gives one.
    |
    | `versions` lists every published version, oldest first. Each entry takes a
    | Y-m-d `date`, the VersionChange classes it introduces in `changes`, and
    | its lifecycle: `deprecated_at` and `sunset_at` dates, a migration `guide`
    | URL, and `retired`, which answers 410 to clients still sending it. An
    | entry dated after today is staged and cannot be selected yet.
    |
    */

    'versioning' => [

        'enabled' => env('API_TOOLKIT_VERSIONING_ENABLED', false),

        'header' => 'Api-Version',

        'group' => 'api',

        'fallback' => null,

        'versions' => [],

    ],

    /*
    |---------------------------------------------------------------------------
    | Repositories
    |---------------------------------------------------------------------------
    |
    | The per-query repository cache is configured in the
    | sinemacula/laravel-repositories package, under `repositories.cache`.
    |
    */

    'repositories' => [

        // Allow the `random` order keyword. Off by default because a random
        // sort reads the whole table; while off it is treated as a column name
        'allow_random_order' => env('API_TOOLKIT_REPOSITORIES_ALLOW_RANDOM_ORDER', false),

    ],

    /*
    |---------------------------------------------------------------------------
    | Query Cost
    |---------------------------------------------------------------------------
    |
    | Caps on the structural cost of a single request, which is rejected with a
    | 422 naming the parameter, the cap and the value supplied. Tune them to
    | your own traffic; 0 or null disables a cap, and a negative one is
    | rejected.
    |
    | `max_bytes`       - byte length of the filter document.
    | `max_parse_depth` - levels the filter document nests, objects and lists
    |                     alike.
    | `max_depth`       - levels the filter dispatcher descends; a logical group
    |                     or a relation subquery is one level.
    | `max_nodes`       - total filter keys visited.
    | `max_in_items`    - items in one operator value list, such as `$in`.
    | `max_order_keys`  - sort columns.
    | `max_aggregates`  - relation aggregates, across every resource type.
    | `max_offset`      - rows skipped to reach a page, (page - 1) x page size;
    |                     cursor pagination is exempt. It also bounds the
    |                     count: a total past the last page it allows stops
    |                     there, with `meta.total_capped` true and no
    |                     `Total-Count`. 0 counts every match.
    |
    */

    'query_cost' => [

        'max_bytes' => env('API_TOOLKIT_QUERY_COST_MAX_BYTES', 8192),

        'max_parse_depth' => env('API_TOOLKIT_QUERY_COST_MAX_PARSE_DEPTH', 16),

        'max_depth' => env('API_TOOLKIT_QUERY_COST_MAX_DEPTH', 3),

        'max_nodes' => env('API_TOOLKIT_QUERY_COST_MAX_NODES', 100),

        'max_in_items' => env('API_TOOLKIT_QUERY_COST_MAX_IN_ITEMS', 500),

        'max_order_keys' => env('API_TOOLKIT_QUERY_COST_MAX_ORDER_KEYS', 3),

        'max_aggregates' => env('API_TOOLKIT_QUERY_COST_MAX_AGGREGATES', 5),

        'max_offset' => env('API_TOOLKIT_QUERY_COST_MAX_OFFSET', 500000),

    ],

    /*
    |---------------------------------------------------------------------------
    | Free-Text Search
    |---------------------------------------------------------------------------
    |
    | Bounds on the `search` parameter, which matches only the root resource's
    | searchable columns. A term outside them is rejected with a 422.
    |
    | `min_word_length` is the shortest word a term may carry, at least 3, since
    | shorter words are answered wrongly or by a full scan on supported engines.
    |
    | `max_length` and `max_words` cap the length and word count of a term.
    |
    | Drivers ship for MySQL, PostgreSQL and SQLite; any other connection,
    | MariaDB included, refuses a search until a driver is registered for it.
    | The backing indexes are the application's to create: on MySQL an
    | anywhere-match needs one FULLTEXT ... WITH PARSER ngram index over exactly
    | its columns and cannot sit beside another strategy; on PostgreSQL prefix
    | and anywhere matches need a pg_trgm trigram index; an equality match needs
    | an ordinary index leading with the column.
    |
    */

    'search' => [

        'min_word_length' => env('API_TOOLKIT_SEARCH_MIN_WORD_LENGTH', 3),

        'max_length' => env('API_TOOLKIT_SEARCH_MAX_LENGTH', 128),

        'max_words' => env('API_TOOLKIT_SEARCH_MAX_WORDS', 10),

        // Seconds the request-time index proof is shared before the catalogue
        // is read again; a migration or api-toolkit:invalidate-metadata retires
        // it sooner. 0 keeps it for one operation
        'index_proof_ttl' => env('API_TOOLKIT_SEARCH_INDEX_PROOF_TTL', 60),

        // Connection names (config/database.php keys) allowed to serve a search
        // no index can be proved for. A listed connection may scan the whole
        // table on every request, so name development connections only. SQLite
        // can never prove an index, so it must be listed to serve a search
        'unverified_connections' => [],

    ],

    /*
    |---------------------------------------------------------------------------
    | Deferred Writes
    |---------------------------------------------------------------------------
    |
    | The write pool buffers inserts from repositories using the Deferrable
    | trait and flushes them as bulk INSERTs at the end of the request, command
    | or job. Buffered records are lost if the process dies before the flush.
    |
    | `chunk_size` is the most records per INSERT. A wide table's chunks are
    | cut further so no INSERT binds more than 32766 values.
    |
    | `pool_limit` is the buffered record count that triggers a flush. Records
    | a failed flush kept do not count toward it.
    |
    | `on_failure` decides what a failed chunk insert does:
    |   'collect' - keep the failed records for the next flush (default).
    |   'throw'   - throw WritePoolFlushException on the first failure, keeping
    |               the failed and unprocessed records.
    |   'log'     - log a warning and drop the failed records; only for
    |               disposable writes such as telemetry.
    |
    | `transactional` makes each table's inserts all-or-nothing.
    |
    | `rethrow_at_boundary` re-throws a 'throw' strategy failure at the
    | lifecycle boundary instead of only reporting it.
    |
    | `invalidate_query_cache` clears the repository query cache for every
    | table a boundary flush wrote to. Repositories on a custom cache store or
    | key prefix must invalidate themselves.
    |
    */

    'deferred_writes' => [

        'chunk_size' => env('API_TOOLKIT_DEFERRED_WRITES_CHUNK_SIZE', 500),

        'pool_limit' => env('API_TOOLKIT_DEFERRED_WRITES_POOL_LIMIT', 10000),

        'on_failure' => env('API_TOOLKIT_DEFERRED_WRITES_ON_FAILURE', 'collect'),

        'transactional' => env('API_TOOLKIT_DEFERRED_WRITES_TRANSACTIONAL', false),

        'rethrow_at_boundary' => env('API_TOOLKIT_DEFERRED_WRITES_RETHROW_AT_BOUNDARY', false),

        'invalidate_query_cache' => env('API_TOOLKIT_DEFERRED_WRITES_INVALIDATE_QUERY_CACHE', true),

    ],

    /*
    |---------------------------------------------------------------------------
    | Cache Lifecycle
    |---------------------------------------------------------------------------
    |
    | Under Octane and on a non-sync queue worker, the toolkit's per-operation
    | state is reset after every Octane operation and queue job attempt, so
    | long-lived workers do not grow and pick up invalidations made elsewhere.
    |
    | `migrations` invalidates the cached schema metadata whenever a migration
    | run applies or rolls back a migration or loads a stored schema dump.
    |
    */

    'lifecycle' => [

        'migrations' => env('API_TOOLKIT_LIFECYCLE_MIGRATIONS', true),

    ],

    /*
    |---------------------------------------------------------------------------
    | Services
    |---------------------------------------------------------------------------
    |
    | `correlation_header` is the request header ServiceContext::fromRequest()
    | reads the correlation id from. A value of 1 to 128 printable ASCII
    | characters with no whitespace is used as given; otherwise an id is
    | generated. Null or an empty string always generates one.
    |
    */

    'services' => [

        'correlation_header' => env('API_TOOLKIT_SERVICES_CORRELATION_HEADER', 'X-Request-Id'),

    ],

    /*
    |---------------------------------------------------------------------------
    | Notifications
    |---------------------------------------------------------------------------
    |
    | `enable_logging` writes an audit log entry for notification events.
    |
    | `excluded_classes` lists notification classes left out of the audit log.
    |
    | `log_channel` is the log channel the audit log is written to; null uses
    | the application's default channel.
    |
    */

    'notifications' => [

        'enable_logging' => env('API_TOOLKIT_NOTIFICATIONS_ENABLE_LOGGING', true),

        'excluded_classes' => [
            // e.g. VerifyEmail::class
        ],

        'log_channel' => env('API_TOOLKIT_NOTIFICATIONS_LOG_CHANNEL'),

    ],

    /*
    |---------------------------------------------------------------------------
    | Middleware
    |---------------------------------------------------------------------------
    |
    | `maintenance_mode_swap.enabled` replaces Laravel's
    | PreventRequestsDuringMaintenance in the global stack with the toolkit's,
    | in the same position after HandleCors. Nothing is added if Laravel's is
    | not registered.
    |
    | `json_pretty_print` registers the JsonPrettyPrint middleware, letting
    | clients request pretty-printed JSON; `scope` is 'global' or 'api' (the api
    | middleware group only).
    |
    | `throttle.enabled` registers the toolkit's ThrottleRequests as the
    | 'throttle' alias, using the Redis variant when the default cache store
    | uses the 'redis' driver. `throttle.class` replaces it with your own class,
    | for example one using ThrottleRequestsTrait that overrides
    | resolveRequestSignature() to key guests by something other than their IP.
    |
    */

    'middleware' => [

        'maintenance_mode_swap' => [
            'enabled' => true,
        ],

        'json_pretty_print' => [
            'enabled' => true,
            'scope'   => 'global',
        ],

        'throttle' => [
            'enabled' => true,
            'class'   => null,
        ],

    ],

    /*
    |---------------------------------------------------------------------------
    | Idempotency
    |---------------------------------------------------------------------------
    |
    | A route opts in with the 'idempotent' middleware, or 'idempotent:required'
    | to refuse a write that sends no Idempotency-Key header.
    |
    | `store` is the cache store keeping keys and responses; null uses the
    | default store. It must support atomic locks and be shared by every server.
    |
    | `ttl` is the seconds a stored response is replayed for.
    |
    | `lock_timeout` is the seconds a request holds its key while it runs. Keep
    | it above the slowest action, or a retry can run the action again.
    |
    | `replayed_headers` lists the response headers stored and replayed beside
    | Content-Type, which always is. Set-Cookie is refused.
    |
    | `encrypt` encrypts each stored response with the application's encrypter.
    |
    */

    'idempotency' => [

        'store' => env('API_TOOLKIT_IDEMPOTENCY_STORE'),

        'ttl' => env('API_TOOLKIT_IDEMPOTENCY_TTL', 86400),

        'lock_timeout' => env('API_TOOLKIT_IDEMPOTENCY_LOCK_TIMEOUT', 60),

        'replayed_headers' => ['Location', 'ETag'],

        'encrypt' => env('API_TOOLKIT_IDEMPOTENCY_ENCRYPT', false),

    ],

    /*
    |---------------------------------------------------------------------------
    | Maintenance Mode
    |---------------------------------------------------------------------------
    |
    | `except` lists the URIs that stay reachable during maintenance mode.
    |
    */

    'maintenance_mode' => [

        'except' => [],

    ],

];
