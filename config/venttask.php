<?php

declare(strict_types=1);

return [

    'modules' => [
        App\Modules\Platform\Providers\PlatformServiceProvider::class,
        App\Modules\Tenancy\Providers\TenancyServiceProvider::class,
        App\Modules\Accounts\Providers\AccountsServiceProvider::class,
        App\Modules\Projects\Providers\ProjectsServiceProvider::class,
        App\Modules\Tasks\Providers\TasksServiceProvider::class,
        App\Modules\Fields\Providers\FieldsServiceProvider::class,
        App\Modules\Collaboration\Providers\CollaborationServiceProvider::class,
        App\Modules\Files\Providers\FilesServiceProvider::class,
        App\Modules\Notifications\Providers\NotificationsServiceProvider::class,
        App\Modules\Search\Providers\SearchServiceProvider::class,
        App\Modules\Import\Providers\ImportServiceProvider::class,
        App\Modules\Export\Providers\ExportServiceProvider::class,
        App\Modules\Billing\Providers\BillingServiceProvider::class,
        App\Modules\Localization\Providers\LocalizationServiceProvider::class,
        App\Modules\Realtime\Providers\RealtimeServiceProvider::class,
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

    'ventsso' => [
        'base_url' => env('VENTSSO_BASE_URL', 'https://sso.ventureco.app'),
        'client_id' => env('VENTSSO_CLIENT_ID', 'venttask'),
        'client_secret' => env('VENTSSO_CLIENT_SECRET'),
        'redirect_uri' => env('VENTSSO_REDIRECT_URI'),
    ],

    'ventmail' => [
        'base_url' => env('VENTMAIL_BASE_URL', 'https://api.ventmail.app'),
        'api_key' => env('VENTMAIL_API_KEY'),
    ],

    'ventpay' => [
        'base_url' => env('VENTPAY_BASE_URL', 'https://pay.ventureco.app'),
        'api_key' => env('VENTPAY_API_KEY'),
        'webhook_secret' => env('VENTPAY_WEBHOOK_SECRET'),
        'grace_hours' => 72,
    ],

    'ventsec' => [
        'base_url' => env('VENTSEC_BASE_URL', 'https://sec.ventureco.app'),
        'api_key' => env('VENTSEC_API_KEY'),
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

    'asana' => [
        'api_base_url' => env('ASANA_API_BASE_URL', 'https://app.asana.com/api/1.0'),
        'allowed_download_hosts' => ['app.asana.com', 'asana-user-private-us-east-1.s3.amazonaws.com', 's3.amazonaws.com'],
        'undo_days' => 7,
    ],

    'undo' => [
        'ui_seconds' => 8,
        'server_ttl_seconds' => 60,
    ],

    'trash' => [
        'retention_days' => 30,
    ],

    'free_workspaces_per_account' => 3,

    'default_entitlements' => [
        'seats.max' => 1000,
        'projects.active.max' => 1000,
        'guests.max' => 10,
        'storage.gb' => 120,
        'file.max_mb' => 250,
        'views.calendar' => true,
        'custom_fields.enabled' => true,
        'private_projects.enabled' => true,
        'trash.retention_days' => 30,
    ],
];
