# ADR-0012 — Valós idő és ütközéskezelés

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Több kliens egyszerre szerkeszt.

## Döntés

Reverb privát csatornák; mezőszintű utolsó-írás-nyer verziószámmal (`If-Match`, ütközés 409); a leírás zárolás-jelzéses; CRDT nincs a v1-ben.

## Következmények

A felület információs toasttal jelzi mások változását.
