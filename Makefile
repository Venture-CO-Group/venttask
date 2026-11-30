SHELL := /bin/bash
DC := docker compose
APP := $(DC) exec app
RUN := $(DC) run --rm --no-deps app
HTTP_PORT := $(shell grep -E '^HOST_PORT_HTTP=' .env 2>/dev/null | cut -d= -f2)

# Private Venture packages: socialite-ventsso (Composer, GitHub VCS) and @venture-co-group/* (GitHub
# Packages). Tokens come from the environment or from `gh auth token`; never written to a file.
GH_TOKEN_CMD := gh auth token 2>/dev/null
WITH_COMPOSER_AUTH := COMPOSER_AUTH="$${COMPOSER_AUTH:-{\"github-oauth\":{\"github.com\":\"$$($(GH_TOKEN_CMD))\"}}}"
WITH_NODE_AUTH := NODE_AUTH_TOKEN="$${NODE_AUTH_TOKEN:-$$($(GH_TOKEN_CMD))}"

.PHONY: help bootstrap init deps up down restart ps logs sh tinker migrate fresh seed \
        check pint pint-fix stan test test-db test-arch typecheck vitest i18n e2e horizon build bundle smoke

help:
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[33m%-14s\033[0m %s\n", $$1, $$2}'

bootstrap: ## Laravel alap + overlay + csomagok (egyszer, már lefutott)
	./bootstrap.sh

init: ## Tiszta gépen: .env, image, függőségek, kulcs, build, konténerek, migráció, /up
	@[ -f .env ] || cp .env.example .env
	$(WITH_COMPOSER_AUTH) $(DC) build app
	$(MAKE) deps
	@grep -qE '^APP_KEY=.+' .env || $(RUN) php artisan key:generate --ansi
	npm run build
	$(DC) up -d --wait
	$(MAKE) migrate
	$(MAKE) smoke

deps: ## Composer + npm függőségek (privát csomagok tokennel a környezetből / gh-ból)
	$(WITH_COMPOSER_AUTH) $(DC) run --rm --no-deps -e COMPOSER_AUTH app composer install --no-interaction --prefer-dist
	$(WITH_NODE_AUTH) npm ci --no-audit --no-fund

smoke: ## /up a Caddyn át
	curl -fsS -o /dev/null -w '/up %{http_code}\n' http://localhost:$(or $(HTTP_PORT),8070)/up

up: ## Konténerek indítása (egészségesre vár)
	$(DC) up -d --wait

down: ## Konténerek leállítása
	$(DC) down

restart: ## Újraindítás
	$(DC) restart

ps: ## Konténerállapot
	$(DC) ps

logs: ## Logok követése
	$(DC) logs -f --tail=100

sh: ## Shell az app konténerben
	$(APP) bash

tinker: ## Tinker
	$(APP) php artisan tinker

migrate: ## Migrációk az owner szereppel (RLS-policyk is)
	$(APP) php artisan migrate --database=pgsql_owner --force

fresh: ## Dev adatbázis újraépítése (csak local)
	$(APP) php artisan migrate:fresh --database=pgsql_owner --seed

seed: ## Seed
	$(APP) php artisan db:seed

check: pint stan test typecheck vitest i18n bundle ## Teljes ellenőrzés (CI-vel azonos)

pint: ## Kódstílus ellenőrzés
	$(RUN) vendor/bin/pint --test

pint-fix: ## Kódstílus javítás
	$(RUN) vendor/bin/pint

stan: ## Larastan level 6
	$(RUN) vendor/bin/phpstan analyse --memory-limit=1G

# The shared venttask_test schema is rebuilt and then tested under one lock inside the app
# container, so two parallel runs (sessions, agents, the commit gate) cannot drop each other's tables.
TEST_LOCK := flock -w 600 /tmp/venttask-test.lock
TEST_DB := DB_DATABASE=venttask_test php artisan migrate:fresh --database=pgsql_owner --force

# The architecture suite parses the whole App namespace with nikic/php-parser in one process (Pest arch
# expectations); it needs more than the container's 512M, so it runs alone with its own memory limit —
# the same split as in CI, so a fatal error there fails the run instead of hiding in a parallel worker.
ARCH_TESTS := php -d memory_limit=1G vendor/bin/pest --testsuite=Architecture
NON_ARCH_SUITES := --testsuite=Unit,Feature,Contract,Permission,Modules

test: ## Pest (párhuzamos, valódi PostgreSQL; architektúra-tesztekkel)
	$(APP) php artisan config:clear --ansi
	$(DC) exec -T app $(TEST_LOCK) sh -c '$(TEST_DB) && $(ARCH_TESTS) && vendor/bin/pest --parallel $(NON_ARCH_SUITES) --exclude-group=performance && vendor/bin/pest --group=performance'

test-db: ## A venttask_test séma újraépítése az owner szereppel (a tesztek az app szereppel, tranzakcióban futnak)
	$(DC) exec -T app $(TEST_LOCK) sh -c '$(TEST_DB)'

test-arch: ## Csak architektúra-tesztek
	$(DC) exec -T app $(TEST_LOCK) sh -c '$(TEST_DB) && $(ARCH_TESTS)'

typecheck: ## vue-tsc
	npx vue-tsc --noEmit

vitest: ## Frontend unit tesztek
	npx vitest run

i18n: ## Fordítási kulcsok paritása mind az öt nyelven
	node scripts/check-i18n.mjs

e2e: ## Playwright
	npx playwright test

horizon: ## Horizon logok
	$(DC) logs -f horizon

build: ## Frontend build
	npm run build

bundle: build ## Csomagméret-budget (spec 19): első látogatás JS/CSS gzip oldalanként
	node scripts/check-bundle.mjs
