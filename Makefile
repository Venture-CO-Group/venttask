SHELL := /bin/bash
DC := docker compose
APP := $(DC) exec app
RUN := $(DC) run --rm --no-deps app

.PHONY: help bootstrap init up down restart logs sh tinker migrate migrate-owner fresh seed \
        check pint pint-fix stan test test-arch typecheck vitest i18n e2e horizon build

help:
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[33m%-14s\033[0m %s\n", $$1, $$2}'

bootstrap: ## Laravel alap + overlay + csomagok (egyszer)
	./bootstrap.sh

init: ## Tiszta gépen: bootstrap (ha kell), konténerek, migráció
	@[ -f artisan ] || ./bootstrap.sh
	$(DC) up -d --build
	$(MAKE) migrate

up: ## Konténerek indítása
	$(DC) up -d

down: ## Konténerek leállítása
	$(DC) down

restart: ## Újraindítás
	$(DC) restart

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

check: pint stan test typecheck vitest i18n ## Teljes ellenőrzés (CI-vel azonos)

pint: ## Kódstílus ellenőrzés
	$(RUN) vendor/bin/pint --test

pint-fix: ## Kódstílus javítás
	$(RUN) vendor/bin/pint

stan: ## Larastan level 6
	$(RUN) vendor/bin/phpstan analyse --memory-limit=1G

test: ## Pest (párhuzamos, valódi PostgreSQL)
	$(APP) vendor/bin/pest --parallel

test-arch: ## Csak architektúra-tesztek
	$(APP) vendor/bin/pest --testsuite=Architecture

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
