# ADR-0001 — Kanonikus stack és Products box

**Státusz:** elfogadva
**Dátum:** 2026-11-25

## Kontextus

A Venture platform kanonikus stackje Laravel 12 + Vue 3/Inertia; a megosztott csomagok (`@venture/ui`, `socialite-ventsso`, venture-kit) erre szólnak.

## Döntés

A ventTask Laravel 12 (PHP 8.3) moduláris monolit, Vue 3 + TS + Inertia, PostgreSQL 17, Redis + Horizon, Reverb, Meilisearch, Caddy, Docker Compose. Prod: Products box, `task.ventureco.app`, saját adatbázis és DB-szerep.

## Következmények

Más stack csak új ADR-rel. A shared csomagok hiányait a saját repójukban pótoljuk.
