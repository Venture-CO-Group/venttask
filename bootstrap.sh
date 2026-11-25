#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"
ROOT="$(pwd)"
TMP="$ROOT/.bootstrap-tmp"

say() { printf '\n\033[1;33m▶ %s\033[0m\n' "$1"; }
warn() { printf '\033[1;31m! %s\033[0m\n' "$1"; }

if [ -f artisan ] && [ "${FORCE:-0}" != "1" ]; then
  warn "A Laravel már telepítve van (artisan létezik). Újrafuttatás: FORCE=1 ./bootstrap.sh"
  exit 0
fi

command -v docker >/dev/null || { warn "Docker nem található."; exit 1; }
docker info >/dev/null 2>&1 || { warn "A Docker nem fut — indítsd el a Docker Desktopot."; exit 1; }
command -v node >/dev/null || { warn "Node 22+ kell a hoston."; exit 1; }
command -v rsync >/dev/null || { warn "rsync kell a hoston."; exit 1; }

[ -f .env ] || cp .env.example .env

COMPOSER_AUTH_JSON=""
if command -v gh >/dev/null && gh auth status >/dev/null 2>&1; then
  COMPOSER_AUTH_JSON="{\"github-oauth\":{\"github.com\":\"$(gh auth token)\"}}"
else
  warn "gh nincs bejelentkezve — a privát Venture-csomagok telepítése kimaradhat (HUMAN-QUEUE H11)."
fi

say "1/7 PHP-image építése"
docker compose build app

run_php() {
  docker compose run --rm --no-deps -e COMPOSER_AUTH="$COMPOSER_AUTH_JSON" -e COMPOSER_ALLOW_SUPERUSER=1 app "$@"
}

say "2/7 Laravel 12 létrehozása ideiglenes mappában"
rm -rf "$TMP"
run_php composer create-project laravel/laravel:^12.0 .bootstrap-tmp --prefer-dist --no-interaction --no-scripts

say "3/7 Overlay: a repó fájljai nyernek, a Laravel csak a hiányzókat pótolja"
rsync -a --ignore-existing --exclude '.git' --exclude '.env' "$TMP"/ "$ROOT"/
rm -rf "$TMP"
rm -f vite.config.js resources/js/app.js resources/js/bootstrap.js \
      tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php database/database.sqlite \
      database/migrations/0001_01_01_000000_create_users_table.php

php_insert_provider='$f="bootstrap/providers.php";$s=file_get_contents($f);if(!str_contains($s,"ModulesServiceProvider")){$s=str_replace("AppServiceProvider::class,","AppServiceProvider::class,\n    App\\Providers\\ModulesServiceProvider::class,",$s);file_put_contents($f,$s);}'
run_php php -r "$php_insert_provider"

say "4/7 Composer-csomagok"
run_php composer install --no-interaction
run_php composer require --no-interaction -W \
  inertiajs/inertia-laravel laravel/horizon laravel/reverb laravel/scout \
  meilisearch/meilisearch-php http-interop/http-factory-guzzle \
  league/flysystem-aws-s3-v3 laravel/socialite
run_php composer require --dev --no-interaction -W \
  pestphp/pest pestphp/pest-plugin-laravel pestphp/pest-plugin-arch \
  larastan/larastan laravel/pint
run_php composer config repositories.socialite-ventsso vcs https://github.com/venture-co-group/socialite-ventsso
if ! run_php composer require --no-interaction venture/socialite-ventsso; then
  warn "venture/socialite-ventsso nem települt — M0.3 előtt pótolni (HUMAN-QUEUE H11)."
fi

say "5/7 Node-csomagok"
npm pkg set type=module
npm uninstall tailwindcss @tailwindcss/vite >/dev/null 2>&1 || true
npm install --save vue @inertiajs/vue3 intl-messageformat laravel-echo pusher-js
npm install --save-dev typescript vue-tsc @vitejs/plugin-vue @types/node vitest @vue/test-utils jsdom @playwright/test
if ! npm install --save github:venture-co-group/venture-design github:venture-co-group/venture-ui; then
  warn "@venture/design / @venture/ui nem települt — M0.5 előtt pótolni (HUMAN-QUEUE H11)."
fi
npm pkg set scripts.dev="vite" scripts.build="vue-tsc --noEmit && vite build" \
  scripts.typecheck="vue-tsc --noEmit" scripts.test="vitest run" \
  scripts."check:i18n"="node scripts/check-i18n.mjs" scripts.e2e="playwright test"

say "6/7 Kódstílus egységesítése, alkalmazáskulcs, konténerek, adatbázis"
run_php vendor/bin/pint
run_php php artisan key:generate --ansi
docker compose up -d postgres redis meilisearch minio minio-init
sleep 5

say "7/7 Ellenőrzés"
node scripts/check-i18n.mjs
run_php php artisan --version

cat <<'DONE'

Kész. Következő lépések:
  make up        konténerek indítása
  make migrate   migrációk (owner szereppel)
  make check     teljes ellenőrzés
  git add -A && git commit -m "chore: bootstrap Laravel 12 alap"

Utána: venture-kit telepítése, majd Claude Code-ban a docs/prompts/M0.2-skeleton.md.
DONE
