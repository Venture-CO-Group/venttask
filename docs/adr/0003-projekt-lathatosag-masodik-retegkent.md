# ADR-0003 — Projekt-láthatóság második rétegként

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

A privát projekt és a privát task a workspace-en belül is csak a jogosultnak látszhat; ezt az RLS (workspace-szint) nem fedi.

## Döntés

Policy osztályok + globális Eloquent scope; route-bejáró kontrakt-teszt. Más workspace erőforrása mindig 404, soha nem 403.

## Következmények

Minden új route bekerül a bejáró tesztbe.
