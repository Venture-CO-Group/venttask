<?php

declare(strict_types=1);

return [

    // Master switch. Off: record() is a no-op. ventTask (M5.7): on once ventSec's ingest is
    // configured (VENTSEC_INGEST_URL; HUMAN-QUEUE H37) — until then nothing piles up in the outbox.
    'enabled' => (bool) env('SECURITY_EVENTS_ENABLED', filled(env('VENTSEC_INGEST_URL'))),

    // Strict: a policy violation (context key outside the allow-list, e-mail as actor, …) throws.
    // Lenient: it is dropped with a warning and record() never throws. null = strict everywhere
    // except APP_ENV=production.
    'strict' => env('SECURITY_EVENTS_STRICT') === null ? null : (bool) env('SECURITY_EVENTS_STRICT'),

    // source.* of every event (spec 7.1). `app` must match the service account's source in ventSec.
    'source' => [
        'app' => env('SECURITY_EVENTS_APP', 'venttask'),
        'env' => env('SECURITY_EVENTS_ENV', env('APP_ENV', 'production')),
        'instance' => env('SECURITY_EVENTS_INSTANCE', gethostname() ?: 'unknown'),
        'version' => env('APP_VERSION', ''),
    ],

    // The outbox lives in the app's own database. Keep it on the business connection (null =
    // default): only then does it share the business transaction.
    'connection' => env('SECURITY_EVENTS_DB_CONNECTION'),
    'table' => 'security_event_outbox',

    'ingest' => [
        'url' => env('VENTSEC_INGEST_URL'),
        // Source-specific HMAC secret for X-VentSec-Signature (spec 8.2). From the secret store.
        'hmac_secret' => env('VENTSEC_INGEST_HMAC_SECRET'),
        'timeout' => (int) env('VENTSEC_INGEST_TIMEOUT', 10),
        'connect_timeout' => (int) env('VENTSEC_INGEST_CONNECT_TIMEOUT', 3),
    ],

    // ventSSO client_credentials for the ingest service token.
    'auth' => [
        'token_url' => env('VENTSSO_TOKEN_URL'),
        'client_id' => env('VENTSEC_CLIENT_ID'),
        'client_secret' => env('VENTSEC_CLIENT_SECRET'),
        'scope' => env('VENTSEC_INGEST_SCOPE', 'ventsec.ingest'),
        // RFC 8707: production ventSec only takes a token bound to it (https://sec.ventureco.app).
        'resource' => env('VENTSEC_INGEST_RESOURCE', env('VENTSEC_RESOURCE')),
    ],

    'flush' => [
        'batch_size' => 500,
        'max_bytes' => 1024 * 1024,
        'max_batches_per_run' => 20,
        'backoff_base_seconds' => 5,
        'backoff_max_seconds' => 600,
    ],

    // Register security:flush (every 5 s) and security:heartbeat (every 60 s) with the scheduler.
    'schedule' => (bool) env('SECURITY_EVENTS_SCHEDULE', filled(env('VENTSEC_INGEST_URL'))),

    'health' => [
        'degraded_after_seconds' => 900,
        // ~20 minutes of backoff: 5+10+…+320+600 s.
        'failing_after_attempts' => 8,
    ],

    'network' => [
        // Header the edge proxy sets with the ISO country code of the client.
        'geo_header' => env('SECURITY_EVENTS_GEO_HEADER', 'X-Geo-Country'),
    ],
];
