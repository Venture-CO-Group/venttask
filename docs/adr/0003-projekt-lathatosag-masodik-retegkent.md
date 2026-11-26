# ADR-0003 — Projekt-láthatóság második rétegként

**Státusz:** elfogadva (Tamás, 2026-11-26)
**Dátum:** 2026-11-25

## Kontextus

A privát projekt és a privát task a workspace-en belül is csak a jogosultnak látszhat; ezt az RLS (workspace-szint) nem fedi.

## Döntés

Policy osztályok + globális Eloquent scope; route-bejáró kontrakt-teszt. Más workspace erőforrása mindig 404, soha nem 403.

## Következmények

Minden új route bekerül a bejáró tesztbe.

## Megvalósítás (M1.1, jóváhagyva — H18)

A „Policy” szerepét a `Projects\Application\Queries\ProjectAccess` és a `Tasks\Application\Queries\TaskAccess` tölti be (szerep és láthatósági SQL egy helyen), az akciók ezeken át döntenek 404 / 403 között. Alapértelmezett global scope (`VisibleProjectsScope`, `VisibleTasksScope`) szűr minden modell-lekérdezést; kikapcsolni csak névvel, indoklással lehet. A task láthatósága a gyökér-taskét követi. Kontrakt-teszt: `tests/Architecture/ProjectVisibilityWalkerTest.php` minden `{project}`/`{task}`/`{section}` route-ra.
