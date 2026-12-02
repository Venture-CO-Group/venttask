# Telepítés (Products box)

Az M5-ben készül el. Irány: GitHub Actions → GHCR image → Products box, Docker Compose, Caddy
TLS a `task.ventureco.app`-ra, saját PostgreSQL-adatbázis és szerepek, napi dump Wasabi EU
Object Lock bucketbe, heti visszaállítás-teszt.

## Lépések telepítéskor (eddig ismert)

- `php artisan migrate --database=pgsql_owner --force`
- `php artisan search:reindex` — Meilisearch-indexek és beállításaik (idempotens; ADR-0014).
  Éles env: `SCOUT_DRIVER=meilisearch`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY` (master/admin kulcs,
  csak szerveren), `SEARCH_INDEX_PREFIX=production_`.

## Workspace azonnali, végleges törlése (M6.12, csak vészhelyzetben)

A tulajdonos a felületen töröl (Beállítások · Általános → Veszélyzóna; 30 nap export / visszaállítás, utána a
napi `workspaces:purge-deleted` töröl). Ha mégis azonnal kell:

    docker compose -f compose.prod.yml exec app php artisan workspaces:purge <slug> --now --confirm=<slug> --reason="<ticket-azonosító>" [--operator=<operátor-azonosító>]

- `--reason`: **csak a ticket azonosítója** (pl. `SUP-1234`) — név, e-mail cím vagy más személyes adat nem
  kerülhet bele, mert az append-only audit-naplóba íródik (24 hónap).
- `--operator`: az operátor azonosítója (nem a neve); ha elmarad, az OS-felhasználó kerül az auditba.
- Félbeszakadt futás után a workspace már nem állítható vissza; a napi job befejezi, vagy futtasd újra.
- Előfeltétel (H72): a Wasabi éles kulcsán `s3:ListBucketVersions` és `s3:DeleteObjectVersion` jog, a
  bucketen nincs Object Lock — különben a verziók nem törölhetők, és a purge hibával megáll.
