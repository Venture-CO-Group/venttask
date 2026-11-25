# ADR-0005 — Visszavonás mint elsőrangú művelet

**Státusz:** javasolt — Tamás jóváhagyása kell
**Dátum:** 2026-11-25

## Kontextus

A felület elve: visszavonás megerősítés helyett.

## Döntés

Minden destruktív Action `UndoToken`-t ad (felületen 8 s, szerveroldalon 60 s érvényes, egyszer használható, kiadóhoz és workspace-hez kötött). Megerősítő dialógus csak: workspace törlése, lomtár ürítése, import elvetése, tag eltávolítása.

## Következmények

Új destruktív művelet Undo nélkül nem mergelhető.
