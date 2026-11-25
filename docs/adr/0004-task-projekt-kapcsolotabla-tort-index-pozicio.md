# ADR-0004 — Task ↔ projekt kapcsolótábla, tört indexű pozíció

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Az Asana-import veszteségmentességéhez egy tasknak több projektben is lennie kell, projektenként saját szekcióval és sorrenddel.

## Döntés

`project_tasks` (task_id, project_id, section_id, position). A `position` tört indexű szöveges kulcs; áthelyezés egyetlen sort ír. A `tasks` táblán nincs `section_id`.

## Következmények

Időnkénti újrasúlyozás háttérjobbal.
