<?php

declare(strict_types=1);
use App\Modules\Accounts\Providers\AccountsServiceProvider;
use App\Modules\Api\Providers\ApiServiceProvider;
use App\Modules\Billing\Providers\BillingServiceProvider;
use App\Modules\Collaboration\Providers\CollaborationServiceProvider;
use App\Modules\Export\Providers\ExportServiceProvider;
use App\Modules\Fields\Providers\FieldsServiceProvider;
use App\Modules\Files\Infrastructure\S3Settings;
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
        // M7.6 (ADR-0020): personal API keys for /api/v1; M7.7 (ADR-0021): outgoing webhooks.
        ApiServiceProvider::class,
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
        // M6.7 E5: browser push through the push services with VAPID (HUMAN-QUEUE H39); Null until then.
        'push' => env('WEB_PUSH_LIVE', false) ? 'vapid' : 'null',
        // M6.8 I2: e-mail to task through ventMail's inbound routing (HUMAN-QUEUE H40); Null until then.
        'inbound_mail' => env('VENTMAIL_INBOUND_LIVE', false) ? 'ventmail' : 'null',
        // M6.8 G1: Google Drive links through the member's own Google account (HUMAN-QUEUE H38); Null until then.
        'cloud_drive' => env('GOOGLE_DRIVE_LIVE', false) ? 'google' : 'null',
        // M6.9: the Claude AI assistant through the Messages API (HUMAN-QUEUE H44); Null until then.
        'assistant' => env('CLAUDE_LIVE', false) ? 'claude' : 'null',
        'file_storage' => env('FILE_STORAGE_DRIVER', 'fake'),
        // M7.7 (ADR-0021): outgoing webhooks leave the server only once its HTTPS egress is opened (HUMAN-QUEUE); Null until then.
        'webhooks' => env('WEBHOOKS_LIVE', false) ? 'curl' : 'null',
        // M8.1.2 (ADR-0028): boards through the monday.com API with the user's own token (HUMAN-QUEUE H90); Null until then.
        'monday_api' => env('MONDAY_API_LIVE', false) ? 'http' : 'null',
    ],

    /*
     * The *_LIVE flags themselves, as switched by a human (HUMAN-QUEUE). null = the
     * integration has no flag (its driver is chosen directly).
     */
    // M6.1: product switches that wait for an owner decision.
    'features' => [
        // U5: the light theme (venture-design 2.5.0's light tokens, approved — HUMAN-QUEUE H43). On by
        // default; the flag stays as a kill switch (false: everyone sees dark, their choice is kept).
        'light_theme' => (bool) env('VENTTASK_LIGHT_THEME', true),
        // M6.8 I2: e-mail to task. Owner, 2026-11-30: not needed now — backlog M7 (ventMail inbound
        // blockers, HUMAN-QUEUE H40). Off: no Settings card, the inbound webhook and the personal
        // address API are 404, no address is made. The code stays so it can come back.
        'mail_in' => (bool) env('VENTTASK_MAIL_IN', false),
        // M7.10 (ADR-0024): shared editing over CRDT (Yjs updates over REST + a thin Reverb signal).
        // Off: the /crdt endpoints are 404, the crdt.* channels refuse everyone, the client never loads
        // the Yjs chunk. The task description switches to it in M7.11.
        'crdt' => (bool) env('VENTTASK_CRDT', false),
    ],

    // Local e2e only: multiplies the literal `throttle:N,M` limits when APP_ENV=local (the Playwright
    // suite reuses one account). Ignored in every other environment — production keeps the literal limits.
    'throttle_multiplier' => max(1, (int) env('VENTTASK_THROTTLE_MULTIPLIER', 1)),

    'live_flags' => [
        'ventsso' => (bool) env('VENTSSO_ORG_API_LIVE', false),
        // M6.1: profile writes through the Admin API (needs admin:users:write on the key, H42).
        'ventsso_profile' => (bool) env('VENTSSO_PROFILE_API_LIVE', false),
        // M6.13 (H19): the nightly reconcile asks ventSSO's Admin API for every account (needs
        // admin:users:read on the key); off: the Null check erases nobody.
        'ventsso_reconcile' => (bool) env('VENTSSO_RECONCILE_LIVE', false),
        'ventmail' => (bool) env('VENTMAIL_LIVE', false),
        'ventpay' => (bool) env('VENTPAY_LIVE', false),
        'ventsec' => (bool) env('VENTSEC_SCAN_LIVE', false),
        'web_push' => (bool) env('WEB_PUSH_LIVE', false),
        'ventmail_inbound' => (bool) env('VENTMAIL_INBOUND_LIVE', false),
        'google_drive' => (bool) env('GOOGLE_DRIVE_LIVE', false),
        'claude' => (bool) env('CLAUDE_LIVE', false),
        'webhooks' => (bool) env('WEBHOOKS_LIVE', false),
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

    // M7.10 (ADR-0024): CRDT limits. The server never reads a Yjs update; it only bounds and orders them.
    'crdt' => [
        // The subjects with HTTP routes. 'doc' is known to the store and the channel but not wired (M7: backlog).
        'subjects' => ['task_description'],
        'max_update_bytes' => 65536,
        'max_snapshot_bytes' => 1048576,
        // Past this many updates since the last snapshot, the next writer is asked for one.
        'snapshot_every' => 500,
        'pull_limit' => 500,
        // A pull answers at most this many bytes of updates (the first one always); the rest on the next pull.
        'pull_bytes' => 2_097_152,
        // Past this many bytes since the last snapshot the log restarts from the canonical text (new epoch).
        'max_bytes_since_snapshot' => 16_777_216,
        // An epoch older than this restarts from the canonical text at night once idle (spec 18: no
        // deleted words or erased names linger in the log).
        'max_epoch_age_days' => 30,
        // Per member, per minute (every subject together). A client sends at most ~5 batches a second.
        'updates_per_minute' => (int) env('VENTTASK_CRDT_UPDATES_PER_MINUTE', 600),
        // Typing makes small updates; a paste is at most one 64 KB update.
        'bytes_per_minute' => 1_048_576,
        'snapshots_per_minute' => 6,
        'checkpoints_per_minute' => 30,
        // A client that cannot load the shared state asks for a new epoch (its editors' unsaved typing goes).
        'resets_per_minute' => 3,
        // Updates a snapshot covers are dropped after this many days (a dead epoch's at once).
        'retention_days' => 7,
        // A person's checkpoints within this many minutes make one line in the task's activity.
        'activity_fold_minutes' => 15,
    ],

    // Search (spec 7.6): Meilisearch index names start with this (one engine, several environments).
    'search' => [
        'prefix' => env('SEARCH_INDEX_PREFIX', env('APP_ENV', 'local').'_'),
    ],

    // M7.6 (ADR-0020): personal API keys (`vtk_…`) for /api/v1.
    'api' => [
        // Requests per minute, per key (on top of the routes' own limits).
        'requests_per_minute' => 600,
        // Refused key attempts (malformed, unknown, revoked, expired) per client address and minute.
        'failures_per_minute' => 30,
        // A new key lives this long unless its maker chooses (never longer than max_days; never forever).
        'default_days' => 90,
        'max_days' => 365,
        // Expired and revoked keys stay listed (dimmed) this long for the audit, then api-tokens:prune deletes them.
        'keep_days' => 30,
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
        // M8.0 (HUMAN-QUEUE H87): the invitation's intro names the invited address. Set to false once ventMail's
        // live template shows it (ventMail 1.6.1+, `recipient_email`); true is right with either template.
        'invitation_address_in_intro' => (bool) env('VENTMAIL_INVITATION_ADDRESS_IN_INTRO', true),
        // M6.8 I2 (H40): the inbound webhook's signing secret (HMAC-SHA256 over "<t>.<raw body>"); empty = no endpoint.
        'inbound_secret' => env('VENTMAIL_INBOUND_SECRET', ''),
        // The domain ventMail routes to us: <token>@in.task.ventureco.app.
        'inbound_domain' => env('VENTMAIL_INBOUND_DOMAIN', 'in.task.ventureco.app'),
    ],

    /*
     * M6.7 E5: Web Push (VAPID, RFC 8292). The public key (base64url, uncompressed P-256 point) is what
     * browsers subscribe with; the private key is a PEM (base64 of the whole PEM, one env line) and only
     * the live sender reads it. Generated on the server (HUMAN-QUEUE H39), never in the repo.
     */
    'web_push' => [
        'public_key' => env('VAPID_PUBLIC_KEY', ''),
        'private_key' => env('VAPID_PRIVATE_KEY', ''),
        'subject' => env('VAPID_SUBJECT', 'mailto:notify@task.ventureco.app'),
        // The only hosts the server ever POSTs a push to (a subscription's endpoint is client input: SSRF guard).
        'hosts' => ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', '*.push.apple.com', '*.notify.windows.com'],
        // Devices per account (a browser per device; old ones are replaced, the oldest first).
        'max_devices' => 10,
    ],

    // M6.7 I4: ventMail's template for the weekly summary. The same `venttask_digest` until the owner
    // creates `venttask_digest_weekly` in ventMail (HUMAN-QUEUE H41) — the request stays compatible.
    'digest' => [
        'weekly_template' => env('VENTTASK_DIGEST_WEEKLY_TEMPLATE', 'venttask_digest'),
    ],

    // M5.1 (spec 16, ADR-0013): ventPay — entitlements, checkout, the card page, seats. ventPay takes a
    // ventSSO client_credentials token for its own address (RFC 8707 `resource`), not an API key; the
    // client is registered in ventPay with the `venttask` customer_ref prefix (HUMAN-QUEUE H6).
    'ventpay' => [
        'base_url' => env('VENTPAY_BASE_URL', 'https://pay.ventureco.app'),
        'token_url' => env('VENTPAY_TOKEN_URL', ''),
        'client_id' => env('VENTPAY_CLIENT_ID', ''),
        'client_secret' => env('VENTPAY_CLIENT_SECRET', ''),
        // The token's audience: ventPay's own address (its VENTPAY_SERVICE_TOKEN_AUDIENCE).
        'resource' => env('VENTPAY_RESOURCE', env('VENTPAY_BASE_URL', 'https://pay.ventureco.app')),
        'scope' => 'ventpay:entitlements.read ventpay:subscriptions.read ventpay:subscriptions.write ventpay:checkout.write',
        // The hex string `ventpay:webhook-key` printed, used as it is (not hex-decoded).
        'webhook_secret' => env('VENTPAY_WEBHOOK_SECRET'),
        'signature_tolerance' => 300,
        // The last known entitlements hold this long while ventPay does not answer (ADR-0013).
        'grace_hours' => 72,
        // A snapshot older than this is asked again (ETag, so usually a 304); a webhook asks at once.
        'refresh_seconds' => 300,
        'timeout' => 5,
        'connect_timeout' => 3,
        // The plan versions a workspace owner can choose (ventPay catalog ids, HUMAN-QUEUE H6). Empty:
        // the plan is not offered. Prices live in ventPay only.
        'plans' => [
            'team' => env('VENTPAY_PLAN_TEAM', ''),
            'business' => env('VENTPAY_PLAN_BUSINESS', ''),
        ],
        'currencies' => ['HUF', 'EUR', 'USD'],
        // Seats (ventPay 1.33.0, HUMAN-QUEUE H6 step 5): the billable seats are sent as the checkout `quantity` and kept
        // in step with PATCH /v1/subscriptions/{id}. `plans`: the ventPay plan slugs priced per seat (spec 16: Team and
        // Business; a flat price would answer 422 quantity-not-applicable). The sync is queued after `debounce_seconds`
        // (a burst of members is one call); a 409 is looked at again after `defer_seconds`.
        'seats' => [
            'plans' => ['team', 'business'],
            // MIRRORS THE VENTPAY CATALOGUE: each value is that plan's `guests.max` there — change it together with the catalogue.
            // Free guests per plan at checkout (spec 16: Team 10, Business unlimited = the entitlement mapping's 1 000 000);
            // the checkout counts seats before the workspace is on the plan, so it cannot read the plan's `guests.max`.
            'guests' => ['team' => 10, 'business' => 1_000_000],
            'debounce_seconds' => 60,
            'defer_seconds' => 900,
            // A remembered content refusal (422 quantity-*) is not resent for this long, then once more.
            'refusal_hours' => 24,
        ],
        // Where the browser may be sent from a ventPay checkout / card page: exact https origins. ventPay's own
        // address; the provider's two only while ventPay still answers the deprecated `url` as the fallback (remove them
        // when it is dropped).
        'hosted_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('VENTPAY_HOSTED_ORIGINS', 'https://pay.ventureco.app,https://checkout.stripe.com,https://billing.stripe.com'))))),
        // Billing interval sent to the checkout (spec 16: yearly); empty: ventPay's default for the plan.
        'interval' => env('VENTPAY_INTERVAL', 'year'),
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

    // M5.7: ventCookie's consent loader on the public pages only (token + SRI from ventCookie admin →
    // site → snippet; both empty = no loader). Signed-in pages carry no tracking.
    'ventcookie' => [
        'domain_token' => env('VENTCOOKIE_DOMAIN_TOKEN', ''),
        'loader_src' => env('VENTCOOKIE_LOADER_SRC', 'https://cookie.ventureco.app/cdn/v1/loader.js'),
        'loader_sri' => env('VENTCOOKIE_LOADER_SRI', ''),
        // Not the public form pages (/f/*): their URL is the secret and they use no cookies (final M6 review, S4).
        'public_routes' => ['signed-out', 'legal'],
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
        // ADR-0019 key ring: VENTTASK_TOKEN_KEK above is kid "k0"; more keys as `kid:base64` pairs,
        // comma separated (kid = 1–16 of a–z, 0–9), and the kid new secrets are sealed with (default k0).
        // Runbook: docs/runbooks/deploy.md (KEK rotation). Never in the repo.
        'token_keks' => env('VENTTASK_TOKEN_KEKS'),
        'token_kek_active' => env('VENTTASK_TOKEN_KEK_ACTIVE', 'k0'),
    ],

    /*
     * M6.8 G1 (spec 23.8): Google Drive links on tasks. The member's own Google account, OAuth 2.0 with
     * PKCE and ONLY the drive.file scope (plus openid + email for the account's address and its Google
     * Workspace domain, hd). Nothing is downloaded or proxied: ventTask stores the link. The owner
     * creates the Google Cloud project, the web OAuth client and the Picker API key (HUMAN-QUEUE H38).
     */
    'google_drive' => [
        'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
        // The browser key the Picker needs (restricted to the Picker API and to task.ventureco.app).
        'api_key' => env('GOOGLE_DRIVE_PICKER_API_KEY'),
        // The Cloud project number: with drive.file the Picker grants the app access to what was picked.
        'app_id' => env('GOOGLE_DRIVE_APP_ID'),
        // Registered at Google exactly as written here (no wildcard, no trailing slash).
        'redirect_uri' => env('GOOGLE_DRIVE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/integrations/google/callback'),
        'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token_url' => 'https://oauth2.googleapis.com/token',
        'revoke_url' => 'https://oauth2.googleapis.com/revoke',
        'api_base_url' => 'https://www.googleapis.com/drive/v3',
        'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
        // At most this many items per pick; the Picker is told the same.
        'max_items' => 20,
    ],

    /*
     * M6.9 (ADR-0016): the "Ask ventTask" assistant. Server-side only; the key never reaches the
     * browser or a log. The owner sets the key, the model and the monthly budget (HUMAN-QUEUE H44);
     * each workspace's owner or admin turns it on (off by default). A plan holds at most max_changes
     * changes; the quota counts requests per workspace per calendar month (UTC).
     */
    'ai' => [
        'api_key' => env('CLAUDE_API_KEY'),
        'model' => env('CLAUDE_MODEL', 'claude-sonnet-5-5'),
        'effort' => env('CLAUDE_EFFORT', 'low'),
        'base_url' => env('CLAUDE_BASE_URL', 'https://api.anthropic.com'),
        'timeout' => (int) env('CLAUDE_TIMEOUT', 60),
        // One planning call — every turn and retry together — never takes longer than this.
        'deadline_seconds' => (int) env('CLAUDE_DEADLINE_SECONDS', 90),
        'monthly_requests' => (int) env('VENTTASK_AI_MONTHLY_REQUESTS', 500),
        // Extra 7 (owner, 2026-11-30): requests per workspace per UTC day, beside the monthly quota.
        'daily_requests' => (int) env('VENTTASK_AI_DAILY_REQUESTS', 100),
        'per_user_per_minute' => (int) env('VENTTASK_AI_PER_USER_PER_MINUTE', 6),
        'per_workspace_per_minute' => (int) env('VENTTASK_AI_PER_WORKSPACE_PER_MINUTE', 30),
        'max_changes' => 50,
        'max_prompt' => 2000,
        // How long a shown plan can still be applied.
        'plan_ttl_minutes' => 30,
        // Tasks of a project named in the prompt that go to the model (title and fields, never descriptions).
        'max_context_tasks' => 200,
        // ai_requests rows (no content) are deleted after this (assistant:prune).
        'retention_months' => 13,
        // Re-review S-1: the quota is reserved and the result recorded in short transactions of their
        // own on this connection (the app role, RLS), committed apart from the request's; the model
        // call holds no lock and no transaction. Tests set it to the default connection.
        'ledger_connection' => env('VENTTASK_AI_LEDGER_CONNECTION', 'pgsql_ai'),
        // A reservation still `pending` after this was left by a request that died: closed as failed.
        'pending_timeout_seconds' => 180,
        // Live model calls at once on this server (every workspace together); more → 429 ai_busy.
        'concurrency' => (int) env('VENTTASK_AI_CONCURRENCY', 2),
        'busy_retry_after' => 5,
    ],

    'asana' => [
        'api_base_url' => env('ASANA_API_BASE_URL', 'https://app.asana.com/api/1.0'),
        // Only Asana's API host and its attachment bucket (a path-style s3.amazonaws.com would match any bucket).
        'allowed_download_hosts' => ['app.asana.com', 'asana-user-private-us-east-1.s3.amazonaws.com'],
        'attachment_max_bytes' => 100 * 1024 * 1024,
        'undo_days' => 7,
    ],

    'monday' => [
        'api_url' => env('MONDAY_API_URL', 'https://api.monday.com/v2'),
        // A quarterly version of theirs: raising it is a maintenance task, with the tests read again.
        'api_version' => '2026-10',
        // The file stores (US and EU) a public_url points at; the exact hosts, no wildcard. H90: checked with the trial import.
        'allowed_download_hosts' => ['files.monday.com', 'files-monday-com.s3.amazonaws.com', 'prod-euc1-files-monday-com.s3.eu-central-1.amazonaws.com'],
        'attachment_max_bytes' => 100 * 1024 * 1024,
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

    // M6.10 extra 4 (Figma 156:26226): a project export above this many tasks is built in the
    // background and arrives as an Inbox line with a personal signed link valid for this long.
    'exports' => [
        'direct_max_tasks' => 1000,
        'link_hours' => 24,
        // Closing review S4: large (queued) project exports a person may start in an hour.
        'queued_per_hour' => 10,
    ],

    // Files (spec 9, ADR-0006): Wasabi EU in production; locally an S3 stand-in behind Caddy.
    'files' => [
        // M6.0 B10: one env family, FILES_S3_*; the old WASABI_* names are deprecated aliases (a warning
        // is logged while one is set). `deprecated` lists the alias names in use.
        's3' => S3Settings::fromEnv(fn (string $name): mixed => env($name)),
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

    // M6.6 E3: public forms (security review: limits, honeypot, files, retention — PHASE.md M6.6 B).
    'forms' => [
        // Responses per hour from one address (Figma 145:23561: "10 / hour / IP") and to one form.
        'per_ip_hour' => 10,
        'per_form_hour' => 120,
        // Page loads per minute from one address (every token tried counts — no enumeration).
        'page_per_minute' => 60,
        // Files with one response: how many and how large (also never above the plan's file.max_mb).
        'max_files' => 5,
        'file_max_mb' => 20,
        // What one form may announce in uploads per day, all responses together (final M6 review, S1).
        'daily_upload_mb' => 1024,
        'file_types' => [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain', 'text/csv',
            'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
        ],
        // A response faster than this after the page was served is a bot's (answered as if accepted).
        'min_seconds' => 2,
        // A response without a valid stamp is a bot's (answered as if accepted) — until this moment (ISO
        // 8601; set it to the deploy time + 1 day once, for pages served before the stamp was required).
        // Not a date → no grace (logged, never an error).
        'stamp_grace_until' => env('VENTTASK_FORM_STAMP_GRACE_UNTIL'),
        // The stamp is bound to its form and is no longer valid after this (re-review N-2).
        'stamp_max_age_hours' => 24,
        // The submitter's name and e-mail are cleared from responses older than this (forms:prune;
        // 12 months, final M6 review / H58 — the privacy notice must say so).
        'retention_days' => 365,
        // The confirmation e-mail waits for ventMail's venttask_form_receipt template (HUMAN-QUEUE H58).
        'receipt_enabled' => (bool) env('VENTTASK_FORM_RECEIPT', false),
        // At most this many confirmation e-mails a day to one address (nobody's inbox is flooded through us).
        'receipts_per_address_day' => 3,
    ],

    /*
     * M6.8 I1 / I2 (spec 23.8): the personal calendar feed and e-mail to task. Both endpoints are public
     * (no session); the literal throttle:N,M on the routes counts per address, these per feed / address.
     */
    'integrations' => [
        // Calendar clients poll every 15–60 minutes; more than this from one feed in an hour is a 429.
        'ics_per_feed_hour' => 120,
        // At most this many tasks in one feed (the nearest due dates first).
        'ics_max_events' => 1000,
        // E-mails that become tasks from one address in an hour (beyond it: dropped, logged by id).
        'inbound_per_address_hour' => 30,
        // The webhook body, attachments included (base64), and the attachments themselves.
        'inbound_max_body_mb' => 30,
        'inbound_max_attachments' => 10,
        'inbound_attachment_max_mb' => 20,
        // The plain-text body kept as the description (characters).
        'inbound_max_text' => 20000,
    ],

    // Until billing exists (M5.1, M5.2 in the backlog) every workspace gets every feature for free.
    'default_entitlements' => [
        'seats.max' => 1000,
        'projects.active.max' => 1000,
        'guests.max' => 1000,
        'storage.gb' => 120,
        'file.max_mb' => 250,
        'views.calendar' => true,
        'views.timeline' => true,
        'custom_fields.enabled' => true,
        'private_projects.enabled' => true,
        // M7.9 (ADR-0023): fails open until billing; without it no new public board link (rule 10: existing ones stay).
        'public_board_links.enabled' => true,
        'trash.retention_days' => 30,
        // M7.6 (ADR-0020): personal API keys — open until billing exists (owner decision 2026-12-01).
        'api.enabled' => true,
        // M7.7 (ADR-0021, spec 16): webhooks are a Business feature — on until billing exists (fails open, owner 2026-12-01).
        'webhooks.enabled' => true,
    ],

    /*
     * M5.1 (spec 16 „Free" column; venture-security review of PR #113): what a workspace may use once
     * ventPay has answered but grants nothing — revoked, no plan, a confirmed non-customer (404), or a
     * snapshot past the 72-hour grace. Only with VENTPAY_LIVE (the Null driver keeps the defaults).
     * Proposal values, to be confirmed by the owner (HUMAN-QUEUE H6); keys the spec does not price
     * (timeline, public board links) are off. Nothing is taken away here: M5.2 handles over-limit data.
     */
    'free_entitlements' => [
        'seats.max' => 5,
        'projects.active.max' => 5,
        'guests.max' => 2,
        'storage.gb' => 2,
        'file.max_mb' => 25,
        'views.calendar' => false,
        'views.timeline' => false,
        'custom_fields.enabled' => false,
        'private_projects.enabled' => false,
        'public_board_links.enabled' => false,
        'trash.retention_days' => 30,
        'api.enabled' => false,
        'webhooks.enabled' => false,
    ],
];
