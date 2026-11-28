# ADR-0009 — Importer-interfész és idempotens újraimport

**Státusz:** elfogadva (M4.1, 2026-11-28)
**Dátum:** 2026-11-25

## Kontextus

Az Asana-fiókok kiváltásához megismételhető, visszavonható import kell.

## Döntés

`Importer` (`detect`, `preview`, `plan`, `run`); `external_refs` (source, external_id) minden importált entitáson; újrafuttatás frissít, nem duplikál; futásonkénti visszavonás 7 napig.

## Következmények

Trello és monday a v1.1-ben ugyanezen az interfészen.

## Pontosítás (M4.1)

- Az `Importer` csak **olvas**: `format`, `accepts`, `detect`, `preview`, `read` — a forrásból egy
  közös, normalizált `ImportedProject` lesz (szekciók, taskok szülővel, emberek, típusos egyedi
  mezők). A `plan` és a `run` (megfeleltetés, futás, jelentés, visszavonás) minden formátumra
  ugyanaz, ezért az Application rétegben él (M4.2), nem importerenként.
- Egy import (`import_runs`) több forrásfájlt (`import_sources`) tart, fájlonként egy projekttel
  (Figma 118:7908); a fájl presigned URL-re kerül, fájlonként legfeljebb 50 MB, importonként 50 fájl.
- Az általános CSV-nek nincs azonosítója: a külső azonosító a sor tartalmából képzett hash, így
  ugyanaz a fájl újra importálva ugyanazokat a taskokat találja meg.

