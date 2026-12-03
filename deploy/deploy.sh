#!/usr/bin/env bash
# Deploys one ventTask image to the products box.
#
#   deploy.sh sha-<commit>     (a tag of ghcr.io/venture-co-group/venttask, amd64)
#
# Order: pull → copy public/ into the web volume (old hashed chunks stay) → data services up →
# migrate with the owner role → the app roles up → search index settings → health check.
# A failed migration stops before the running release is touched.
set -euo pipefail
cd "${APP_DIR:-/srv/apps/venttask}"

tag="${1:-}"
[[ "$tag" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "usage: deploy.sh <image tag>" >&2; exit 2; }
[ -f .env ] && [ -f owner.env ] || { echo ".env / owner.env missing: run init-env.sh first" >&2; exit 1; }

export VENTTASK_TAG="$tag"
dc() { docker compose -p venttask -f compose.prod.yml "$@"; }
log() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" | tee -a deploy.log; }

log "deploy $tag: pull"
docker pull -q "ghcr.io/venture-co-group/venttask:$tag" >/dev/null

log "publish public/"
dc --profile ops run --rm publish

log "data services"
dc up -d --wait redis meilisearch

log "migrate (owner role)"
dc --profile ops run --rm ops artisan migrate --database=pgsql_owner --force --no-interaction

log "app roles"
dc up -d --wait --remove-orphans app web horizon webhooks scheduler reverb

log "search index settings"
dc --profile ops run --rm ops artisan scout:sync-index-settings --no-interaction || log "scout:sync-index-settings failed (search keeps its previous settings)"

log "health"
for i in $(seq 1 30); do
    if dc exec -T web wget -qO /dev/null --header "Host: task.ventureco.app" http://127.0.0.1:8080/up; then
        [ -f .deployed-tag ] && cp .deployed-tag .previous-tag
        echo "$tag" > .deployed-tag
        log "deploy $tag: healthy"
        exit 0
    fi
    sleep 2
done
log "deploy $tag: /up did not answer 200 — previous tag: $(cat .previous-tag 2>/dev/null || echo none)"
exit 1
