#!/usr/bin/env bash
# Writes /srv/apps/venttask/.env (app role) and owner.env (owner role) once, on the box, from:
#   db.env               the owner role (new-app-db.sh)
#   db-venttask_app.env  the app role (new-app-role.sh)
#   secrets.env          what other Venture services issued for ventTask (ventSSO, ventSec,
#                        ventMail, ventCookie), piped in there and never printed — and, optional,
#                        the Wasabi key pair (FILES_S3_KEY, FILES_S3_SECRET; M6.0 B10, HUMAN-QUEUE H3)
# and generates the app's own secrets here (APP_KEY, Reverb, Meilisearch, Redis, VENTTASK_TOKEN_KEK).
# No value is ever echoed. An existing .env is never overwritten: add a key with set-env.sh.
set -euo pipefail
umask 077
cd "${APP_DIR:-/srv/apps/venttask}"

[ -e .env ] && { echo ".env exists; nothing changed (use set-env.sh for one key)" >&2; exit 1; }
for f in db.env db-venttask_app.env secrets.env; do [ -r "$f" ] || { echo "$f missing" >&2; exit 1; }; done

get() { grep -m1 "^$2=" "$1" | cut -d= -f2-; }
rand() { head -c "$1" /dev/urandom | base64 | tr -d '\n/+=' | head -c "$2"; }
need() { [ -n "$(get secrets.env "$1")" ] || { echo "secrets.env has no $1" >&2; exit 1; }; }
for k in VENTSSO_ADMIN_CLIENT_ID VENTSSO_ADMIN_CLIENT_SECRET VENTSSO_WEBHOOK_SECRET VENTSEC_CLIENT_ID VENTSEC_CLIENT_SECRET VENTSEC_INGEST_HMAC_SECRET VENTMAIL_API_KEY VENTMAIL_BASE_URL VENTMAIL_FROM VENTCOOKIE_DOMAIN_TOKEN VENTCOOKIE_LOADER_SRC VENTCOOKIE_LOADER_SRI; do need "$k"; done

{
    cat <<EOF
APP_NAME=ventTask
APP_ENV=production
APP_DEBUG=false
APP_URL=https://task.ventureco.app
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
LOG_CHANNEL=stderr
LOG_LEVEL=info
TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16

DB_CONNECTION=pgsql
DB_HOST=$(get db.env DB_HOST)
DB_PORT=$(get db.env DB_PORT)
DB_DATABASE=$(get db.env DB_DATABASE)
DB_USERNAME=$(get db-venttask_app.env DB_USERNAME)
DB_PASSWORD=$(get db-venttask_app.env DB_PASSWORD)

SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis
BROADCAST_CONNECTION=reverb
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_PASSWORD=$(rand 48 40)

REVERB_APP_ID=$((100000 + RANDOM))
REVERB_APP_KEY=$(rand 32 24 | tr 'A-Z' 'a-z')
REVERB_APP_SECRET=$(rand 48 40)
REVERB_HOST=reverb
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8080
REVERB_ALLOWED_ORIGINS=task.ventureco.app

SCOUT_DRIVER=meilisearch
MEILISEARCH_HOST=http://meilisearch:7700
MEILISEARCH_KEY=$(rand 48 40)

VENTSSO_BASE_URL=https://sso.ventureco.app
VENTSSO_ISSUER=https://sso.ventureco.app
VENTSSO_TOKEN_URL=https://sso.ventureco.app/oauth/token
VENTSSO_CLIENT_ID=01a21961-c0cb-72e1-acc1-750d1044823c
VENTSSO_CLIENT_SECRET=
VENTSSO_REDIRECT_URI=https://task.ventureco.app/auth/callback
VENTSSO_ORG_API_LIVE=true

VENTSEC_RESOURCE=https://sec.ventureco.app
VENTSEC_INGEST_URL=https://ingest.sec.ventureco.app:8443/ingest/v1/events
VENTSEC_SCAN_LIVE=false

VENTMAIL_LIVE=true
VENTPAY_LIVE=false
# Where a ventPay checkout / card page may send the browser (exact https origins; the provider's two only while ventPay answers the deprecated url).
VENTPAY_HOSTED_ORIGINS=https://pay.ventureco.app,https://checkout.stripe.com,https://billing.stripe.com
# M6.7 E5: browser push stays on the Null driver until the VAPID key pair is in place (HUMAN-QUEUE H39).
WEB_PUSH_LIVE=false
EOF
    # Files (M6.0 B10): one env family, FILES_S3_*. With the Wasabi key pair in secrets.env the s3
    # driver is written (bucket venttask-prod, eu-central-2, path-style: the CSP allows the endpoint's
    # origin); without it uploads stay off — the app says so plainly. Check with venttask:files:check.
    if [ -n "$(get secrets.env FILES_S3_KEY)" ] && [ -n "$(get secrets.env FILES_S3_SECRET)" ]; then
        cat <<EOF
FILE_STORAGE_DRIVER=s3
FILES_S3_ENDPOINT=https://s3.eu-central-2.wasabisys.com
FILES_S3_PUBLIC_ENDPOINT=https://s3.eu-central-2.wasabisys.com
FILES_S3_REGION=eu-central-2
FILES_S3_BUCKET=venttask-prod
FILES_S3_PATH_STYLE=true
EOF
        grep -E '^(FILES_S3_KEY|FILES_S3_SECRET)=' secrets.env
    else
        echo "FILE_STORAGE_DRIVER=off"
    fi
    cat <<EOF

VENTTASK_INTERNAL_API_VERIFIER=jwks
VENTTASK_TOKEN_KEK=$(head -c 32 /dev/urandom | base64)
EOF
    grep -E '^(VENTSSO_ADMIN_CLIENT_ID|VENTSSO_ADMIN_CLIENT_SECRET|VENTSSO_WEBHOOK_SECRET|VENTSEC_CLIENT_ID|VENTSEC_CLIENT_SECRET|VENTSEC_INGEST_HMAC_SECRET|VENTMAIL_API_KEY|VENTMAIL_BASE_URL|VENTMAIL_FROM|VENTCOOKIE_DOMAIN_TOKEN|VENTCOOKIE_LOADER_SRC|VENTCOOKIE_LOADER_SRI)=' secrets.env
} > .env.new

{
    echo "DB_OWNER_USERNAME=$(get db.env DB_USERNAME)"
    echo "DB_OWNER_PASSWORD=$(get db.env DB_PASSWORD)"
} > owner.env.new

chmod 600 .env.new owner.env.new
mv owner.env.new owner.env
mv .env.new .env
echo "written: .env ($(grep -c '=' .env) keys), owner.env; values not shown"
