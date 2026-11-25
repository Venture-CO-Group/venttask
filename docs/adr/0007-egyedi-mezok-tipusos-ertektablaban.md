# ADR-0007 — Egyedi mezők típusos értéktáblában

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Az egyedi mezőknek szűrhetőnek és rendezhetőnek kell lenniük.

## Döntés

`task_field_values` típusos oszlopokkal (text, number, date, option_id, user_sub, bool), nem JSON-ban.

## Következmények

Indexelhető, típusbiztos szűrés.
