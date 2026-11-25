# ADR-0010 — Az Asana-token kezelése

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Az API-migrátorhoz személyes hozzáférési token kell.

## Döntés

A token csak a futás idejére, envelope-titkosítva (`@venture/kms`) tárolódik, a futás végén (siker és hiba ágon) törlődik; logban, kivételben, Inertia propban nem jelenik meg.

## Következmények

venture-security 2. reviewer kötelező.
