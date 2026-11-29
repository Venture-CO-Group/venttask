<?php

declare(strict_types=1);
use App\Modules\Accounts\Providers\AccountsServiceProvider;
use App\Modules\Billing\Providers\BillingServiceProvider;
use App\Modules\Collaboration\Providers\CollaborationServiceProvider;
use App\Modules\Export\Providers\ExportServiceProvider;
use App\Modules\Fields\Providers\FieldsServiceProvider;
use App\Modules\Files\Providers\FilesServiceProvider;
use App\Modules\Import\Providers\ImportServiceProvider;
use App\Modules\Localization\Providers\LocalizationServiceProvider;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Modules\Platform\Providers\PlatformServiceProvider;
use App\Modules\Projects\Providers\ProjectsServiceProvider;
use App\Modules\Realtime\Providers\RealtimeServiceProvider;
use App\Modules\Search\Providers\SearchServiceProvider;
use App\Modules\Tasks\Providers\TasksServiceProvider;
use App\Modules\Tenancy\Providers\TenancyServiceProvider;

return [

    'modules' => [
        PlatformServiceProvider::class,
        TenancyServiceProvider::class,
        AccountsServiceProvider::class,
        ProjectsServiceProvider::class,
        TasksServiceProvider::class,
        FieldsServiceProvider::class,
        CollaborationServiceProvider::class,
        FilesServiceProvider::class,
        NotificationsServiceProvider::class,
        SearchServiceProvider::class,
        ImportServiceProvider::class,
        ExportServiceProvider::class,
        BillingServiceProvider::class,
        LocalizationServiceProvider::class,
        RealtimeServiceProvider::class,
    ],

    'locales' => ['en', 'hu', 'de', 'ru', 'es'],
    'fallback_locale' => 'en',

    'database' => [
        'owner_username' => env('DB_OWNER_USERNAME', 'venttask_owner'),
        'owner_password' => env('DB_OWNER_PASSWORD', ''),
    ],

    'drivers' => [
        'identity' => env('VENTSSO_ORG_API_LIVE', false) ? 'ventsso' : 'fake',
        'mailer' => env('VENTMAIL_LIVE', false) ? 'ventmail' : 'null',
        'billing' => env('VENTPAY_LIVE', false) ? 'ventpay' : 'null',
        'malware_scanner' => env('VENTSEC_SCAN_LIVE', false) ? 'ventsec' : 'null',
        'file_storage' => env('FILE_STORAGE_DRIVER', 'fake'),
    ],

    /*
     * The *_LIVE flags themselves, as switched by a human (HUMAN-QUEUE). null = the
     * integration has no flag (its driver is chosen directly).
     */
    'live_flags' => [
        'ventsso' => (bool) env('VENTSSO_ORG_API_LIVE', false),
        'ventmail' => (bool) env('VENTMAIL_LIVE', false),
        'ventpay' => (bool) env('VENTPAY_LIVE', false),
        'ventsec' => (bool) env('VENTSEC_SCAN_LIVE', false),
        'wasabi' => null,
    ],

    // The outbox is drained right after each commit (and every minute as a safety net).
    'outbox' => [
        'drain_on_commit' => (bool) env('OUTBOX_DRAIN_ON_COMMIT', true),
    ],

    // Realtime (ADR-0012): the queue connection that carries broadcasts (sync in tests).
    'realtime' => [
        'queue_connection' => env('REALTIME_QUEUE_CONNECTION', 'redis-realtime'),
    ],

    // Search (spec 7.6): Meilisearch index names start with this (one engine, several environments).
    'search' => [
        'prefix' => env('SEARCH_INDEX_PREFIX', env('APP_ENV', 'local').'_'),
    ],

    'tenancy' => [
        // A membership revoked in ventSSO stops working within this window, without a new sign-in.
        'membership_resync_seconds' => 300,
        // While ventSSO is unreachable the last mirror keeps serving, but never longer than this
        // after the last successful sync: then scoped requests answer 503 (HUMAN-QUEUE H14).
        'membership_max_staleness_seconds' => 3600,
    ],

    'ops' => [
        // Bearer token for /up/integrations until ventSSO login lands (M0.3). Empty = always 401.
        'integrations_token' => env('UP_INTEGRATIONS_TOKEN'),
    ],

    'ventsso' => [
        'base_url' => env('VENTSSO_BASE_URL', 'https://sso.ventureco.app'),
        'client_id' => env('VENTSSO_CLIENT_ID', 'venttask'),
        'client_secret' => env('VENTSSO_CLIENT_SECRET'),
        'redirect_uri' => env('VENTSSO_REDIRECT_URI'),
        // The Admin API key (M2M, admin:orgs:read + admin:orgs:write) for organisations and members.
        'admin_client_id' => env('VENTSSO_ADMIN_CLIENT_ID'),
        'admin_client_secret' => env('VENTSSO_ADMIN_CLIENT_SECRET'),
    ],

    'ventmail' => [
        'base_url' => env('VENTMAIL_BASE_URL', 'https://api.ventmail.app'),
        'api_key' => env('VENTMAIL_API_KEY'),
        'from' => env('VENTMAIL_FROM', 'ventTask <notify@task.ventureco.app>'),
    ],

    'ventpay' => [
        'base_url' => env('VENTPAY_BASE_URL', 'https://pay.ventureco.app'),
        'api_key' => env('VENTPAY_API_KEY'),
        'webhook_secret' => env('VENTPAY_WEBHOOK_SECRET'),
        'grace_hours' => 72,
    ],

    // ventSec Scan API (H7): a ventSSO machine-to-machine token, the synchronous scan on the private
    // network (the public 443 answers 404 for /scan/*), signed verdicts checked against ventSec's keys.
    'ventsec' => [
        'scan_url' => env('VENTSEC_SCAN_URL', ''),
        'token_url' => env('VENTSEC_TOKEN_URL', ''),
        'client_id' => env('VENTSEC_CLIENT_ID', ''),
        'client_secret' => env('VENTSEC_CLIENT_SECRET', ''),
        'resource' => env('VENTSEC_RESOURCE', 'https://sec.ventureco.app'),
        'scope' => 'ventsec.scan',
        'scan_profile' => 'member-upload',
        'scan_timeout' => (int) env('VENTSEC_SCAN_TIMEOUT', 30),
        'scan_max_bytes' => 25 * 1024 * 1024,
        'verdict_max_age' => 600,
        'verdict_key_pins' => array_values(array_filter(array_map('trim', explode(',', (string) env('VENTSEC_VERDICT_KEY_PINS', ''))))),
        'keys_url' => env('VENTSEC_KEYS_URL', ''),
        'keys_cache_ttl' => 300,
    ],

    'wasabi' => [
        'endpoint' => env('WASABI_ENDPOINT'),
        'public_endpoint' => env('WASABI_PUBLIC_ENDPOINT'),
        'region' => env('WASABI_REGION', 'eu-central-2'),
        'bucket' => env('WASABI_BUCKET', 'venttask-dev'),
        'key' => env('WASABI_KEY'),
        'secret' => env('WASABI_SECRET'),
        'use_path_style' => (bool) env('WASABI_USE_PATH_STYLE', false),
        'download_ttl_seconds' => 300,
    ],

    // M5.7: ventCookie's consent loader on the public pages only (token + SRI from ventCookie admin →
    // site → snippet; both empty = no loader). Signed-in pages carry no tracking.
    'ventcookie' => [
        'domain_token' => env('VENTCOOKIE_DOMAIN_TOKEN', ''),
        // ventCookie proves we control task.ventureco.app (its scanner only visits verified domains).
        'site_verification' => env('VENTCOOKIE_SITE_VERIFICATION', ''),
        'loader_src' => env('VENTCOOKIE_LOADER_SRC', 'https://cookie.ventureco.app/cdn/v1/loader.js'),
        'loader_sri' => env('VENTCOOKIE_LOADER_SRI', ''),
        'public_routes' => ['signed-out', 'landing', 'landing.locale', 'legal'],
    ],

    // spec 17 internal API (M5.7): the ventSSO client ids allowed to call it (ventHub's, H36).
    'internal_api' => [
        // Off until ventHub is live (H36): then the JWKS verifier checks ventSSO service tokens.
        'verifier' => env('VENTTASK_INTERNAL_API_VERIFIER', 'null'),
        // ventSSO client ids (not names) allowed to call it — ventHub's.
        'clients' => array_values(array_filter(explode(',', (string) env('VENTTASK_INTERNAL_API_CLIENTS', 'venthub')))),
        'audience' => env('VENTTASK_INTERNAL_API_AUDIENCE', env('APP_URL')),
        'issuer' => env('VENTSSO_ISSUER', env('VENTSSO_BASE_URL', 'https://sso.ventureco.app')),
    ],

    'crypto' => [
        // The @venture/crypto-core shared library the PHP FFI binding loads (set by the image; ADR-0009).
        'library' => env('CRYPTO_CORE_LIBRARY'),
        // Base64 32-byte key-encryption key for sealed tokens (ADR-0010). Never in the repo.
        'token_kek' => env('VENTTASK_TOKEN_KEK'),
    ],

    'asana' => [
        'api_base_url' => env('ASANA_API_BASE_URL', 'https://app.asana.com/api/1.0'),
        // Only Asana's API host and its attachment bucket (a path-style s3.amazonaws.com would match any bucket).
        'allowed_download_hosts' => ['app.asana.com', 'asana-user-private-us-east-1.s3.amazonaws.com'],
        'attachment_max_bytes' => 100 * 1024 * 1024,
        'undo_days' => 7,
    ],

    'undo' => [
        'ui_seconds' => 8,
        'server_ttl_seconds' => 60,
    ],

    'trash' => [
        'retention_days' => 30,
    ],

    /*
     * Ordered lists with fractional position keys (ADR-0004), for positions:rekey. `lock` is the
     * advisory lock the writers of that list take, filled from its columns (null: its writers take none).
     */
    'position_lists' => [
        ['table' => 'project_tasks', 'partition' => ['project_id', 'section_id'], 'lock' => 'venttask:list:project:{project_id}'],
        ['table' => 'tasks', 'partition' => ['parent_id'], 'where' => 'parent_id is not null', 'lock' => 'venttask:list:subtasks:{parent_id}'],
        ['table' => 'tasks', 'partition' => ['workspace_id', 'created_by'], 'where' => 'parent_id is null', 'lock' => 'venttask:list:private:{created_by}'],
        ['table' => 'sections', 'partition' => ['project_id'], 'lock' => 'venttask:sections:{project_id}'],
        ['table' => 'my_day_entries', 'partition' => ['sub', 'my_day_date'], 'lock' => 'venttask:list:my-day:{sub}'],
        ['table' => 'custom_fields', 'partition' => ['project_id'], 'lock' => 'venttask:fields:{project_id}'],
    ],

    'free_workspaces_per_account' => 3,

    // Files (spec 9, ADR-0006): Wasabi EU in production; locally an S3 stand-in behind Caddy.
    'files' => [
        's3' => [
            'endpoint' => env('FILES_S3_ENDPOINT'),               // the app's own calls (inside the network)
            'public_endpoint' => env('FILES_S3_PUBLIC_ENDPOINT'), // what presigned URLs point browsers at
            'region' => env('FILES_S3_REGION', 'eu-central-2'),
            'bucket' => env('FILES_S3_BUCKET', 'venttask-dev'),
            'key' => env('FILES_S3_KEY'),
            'secret' => env('FILES_S3_SECRET'),
            'path_style' => (bool) env('FILES_S3_PATH_STYLE', true),
        ],
        // Presigned URLs live this long (spec 9: five minutes) and name one object.
        'presign_seconds' => 300,
        // Never stored (data, not code: spec 9).
        'blocked_extensions' => ['exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'ps1', 'vbs', 'js', 'jar', 'sh', 'apk', 'dll', 'lnk', 'reg', 'hta', 'cpl', 'msc', 'pif'],
        // Server-side thumbnails only for these, and only once the file is clean.
        'thumbnail_types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'thumbnail_max_bytes' => 20 * 1024 * 1024,
        // M5.6 security S8: a small file can declare a huge picture; decoding it would exhaust the worker.
        'thumbnail_max_pixels' => 40_000_000,
    ],

    // Until billing exists (M5.1, M5.2 in the backlog) every workspace gets every feature for free.
    'default_entitlements' => [
        'seats.max' => 1000,
        'projects.active.max' => 1000,
        'guests.max' => 1000,
        'storage.gb' => 120,
        'file.max_mb' => 250,
        'views.calendar' => true,
        'custom_fields.enabled' => true,
        'private_projects.enabled' => true,
        'trash.retention_days' => 30,
    ],
];
