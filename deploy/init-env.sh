#!/usr/bin/env bash
# Writes /srv/apps/venttask/.env (app role) and owner.env (owner role) once, on the box, from:
#   db.env               the owner role (new-app-db.sh)
#   db-venttask_app.env  the app role (new-app-role.sh)
#   secrets.env          what other Venture services issued for ventTask (ventSSO, ventSec,
#                        ventMail), piped in there and never printed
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
for k in VENTSSO_ADMIN_CLIENT_ID VENTSSO_ADMIN_CLIENT_SECRET VENTSSO_WEBHOOK_SECRET VENTSEC_CLIENT_ID VENTSEC_CLIENT_SECRET VENTSEC_INGEST_HMAC_SECRET VENTMAIL_API_KEY VENTMAIL_BASE_URL VENTMAIL_FROM; do need "$k"; done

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
FILE_STORAGE_DRIVER=off

VENTCOOKIE_DOMAIN_TOKEN=43U7WQ0ZJHISK5N7U1180JznOZBvbJrPDE5Ijb706Sqr4kx4
VENTCOOKIE_LOADER_SRC=https://cookie.ventureco.app/cdn/v1.2/loader.js
VENTCOOKIE_LOADER_SRI=sha384-RpkOnYb718vogtlqeJfOco8C8jv8m3yCyfvtdwONdOeTRlD1ddhZcL7tK0nQ2LOI

VENTTASK_INTERNAL_API_VERIFIER=jwks
VENTTASK_TOKEN_KEK=$(head -c 32 /dev/urandom | base64)
EOF
    grep -E '^(VENTSSO_ADMIN_CLIENT_ID|VENTSSO_ADMIN_CLIENT_SECRET|VENTSSO_WEBHOOK_SECRET|VENTSEC_CLIENT_ID|VENTSEC_CLIENT_SECRET|VENTSEC_INGEST_HMAC_SECRET|VENTMAIL_API_KEY|VENTMAIL_BASE_URL|VENTMAIL_FROM)=' secrets.env
} > .env.new

{
    echo "DB_OWNER_USERNAME=$(get db.env DB_USERNAME)"
    echo "DB_OWNER_PASSWORD=$(get db.env DB_PASSWORD)"
} > owner.env.new

chmod 600 .env.new owner.env.new
mv owner.env.new owner.env
mv .env.new .env
echo "written: .env ($(grep -c '=' .env) keys), owner.env; values not shown"
