# Telepítés (Products box)

Az M5-ben készül el. Irány: GitHub Actions → GHCR image → Products box, Docker Compose, Caddy
TLS a `task.ventureco.app`-ra, saját PostgreSQL-adatbázis és szerepek, napi dump Wasabi EU
Object Lock bucketbe, heti visszaállítás-teszt.

## Lépések telepítéskor (eddig ismert)

- `php artisan migrate --database=pgsql_owner --force`
- `php artisan search:reindex` — Meilisearch-indexek és beállításaik (idempotens; ADR-0014).
  Éles env: `SCOUT_DRIVER=meilisearch`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY` (master/admin kulcs,
  csak szerveren), `SEARCH_INDEX_PREFIX=production_`.
