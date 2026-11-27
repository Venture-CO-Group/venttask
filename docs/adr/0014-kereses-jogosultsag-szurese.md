# ADR-0014 — Keresés: jogosultság a tokenben és a szerveren

**Státusz:** javasolt
**Dátum:** 2026-11-27

## Kontextus

A ⌘K (spec 7.6) taskokat, projekteket és embereket keres az aktív vagy az összes workspace-emben.
Privát projekt és privát task a workspace-en belül is csak a jogosultnak található (2. szabály);
más workspace semmije nem jelenhet meg (1. szabály). Cél: p95 ≤ 100 ms.

## Döntés

- **Meilisearch**, két index: `tasks` (cím, leírás, kommentek szövege) és `projects` (név), a nevük
  környezeti előtaggal (`SEARCH_INDEX_PREFIX`). A dokumentum hordozza, ki találhatja meg:
  `workspace_id`, `in_project`, `open` (van munkaterület-szintű projektje), `readers` (a projektjei
  tagjai, privát tasknál a létrehozó és a felelős), `archived`.
- **Szűrés a tokenben:** a szerver a tagságból (szerveroldalon számolva) kérésenként egy
  1 perces Meilisearch tenant tokent ír alá a search-only kulccsal; a token keresési szabálya
  indexenként a szerep szerinti szűrő (owner/admin, member, guest — ugyanaz, mint
  `TaskAccess`/`ProjectAccess::visibleSql`). A motor így a szűrőn kívül semmit nem ad vissza.
- **Utóellenőrzés:** minden találatot a szerver a saját workspace-ében, a tag nevében újra
  ellenőriz az adatbázison (`visibleIds`) — ha az index lemaradt, a találat kimarad.
- **Indexelés:** outbox-fogyasztó (`TaskChanged` → a task fája, `ProjectChanged` → a projekt és
  taskjai, `CommentChanged` → a task) → `search` sor → idempotens újraírás az adatbázisból.
  `search:reindex` beállítja az indexeket és mindent újraír (telepítéskor).
- **Ékezet és kis-nagybetű:** a motor maga hajtogat (ő→o, ё→е); amit nem (ß→ss, ł→l, ø→o), az egy
  `folded` mezőben is indexelve van. Embereket a szerver keres a tagok nevében, ugyanígy hajtogatva.
- A kliens nem kap tokent és nem éri el a motort: minden a `/api/v1/search`-ön át megy.

## Következmények

- Projekttagság változása (M3.1) `ProjectChanged`-et kell küldjön, különben a `readers` csak az
  utóellenőrzés miatt marad biztonságos (az új tag addig nem talál, a kivett tag már nem lát).
- Archivált projekt és taskjai alapból nincsenek a találatok közt.
- Mérés (helyi, 3 workspace, ~330 task): szerveroldali p50 5 ms, p95 6 ms.
