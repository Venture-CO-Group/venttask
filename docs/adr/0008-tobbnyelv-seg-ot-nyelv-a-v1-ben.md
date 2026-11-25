# ADR-0008 — Többnyelvűség: öt nyelv a v1-ben

**Státusz:** elfogadva (Tamás, 2026-11-25) — a technika javasolt
**Dátum:** 2026-11-25

## Kontextus

HU, EN, DE, RU, ES mind az indulástól.

## Döntés

ICU MessageFormat; forrás `lang/{en,hu,de,ru,es}/*.json`; a nyelv fiókszintű (`user_profiles.locale`, ventSSO `locale` claim). `check:i18n` blokkoló CI-lépés (kulcs- és változó-paritás). A gyors felvétel értelmezője nyelvenkénti adattáblából dolgozik. Összefűzött mondatdarab tilos.

## Következmények

Minden felhasználói szöveg kulcs. A DE/RU hosszra a komponensek tervezve vannak.
