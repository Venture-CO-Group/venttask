# ADR-0009 — Importer-interfész és idempotens újraimport

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Az Asana-fiókok kiváltásához megismételhető, visszavonható import kell.

## Döntés

`Importer` (`detect`, `preview`, `plan`, `run`); `external_refs` (source, external_id) minden importált entitáson; újrafuttatás frissít, nem duplikál; futásonkénti visszavonás 7 napig.

## Következmények

Trello és monday a v1.1-ben ugyanezen az interfészen.
