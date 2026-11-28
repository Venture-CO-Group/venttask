# Asana fixture-ök

Ide kerülnek a **valódi** Asana-exportok, amelyekre az import tesztjei épülnek (HUMAN-QUEUE H1).

1. Asanában 2–3 különböző projekt: legyen benne altask (2 szint), szekciók, egyedi mező (enum,
   szám, dátum), címke, kész és nyitott task, határidő idővel és anélkül, több projektben szereplő task.
2. Projekt menü ▾ → Export/Print → **CSV**, majd ugyanaz **JSON**-ban.
3. Fájlnév: `<projekt>.csv`, `<projekt>.json`.
4. Személyes adat kitakarása: nevek és e-mailek cseréje álnévre — **következetesen** (ugyanaz az
   ember mindenhol ugyanaz az álnév), mert az ember-megfeleltetést is ezen teszteljük.

A fixture-ök alapján frissül a spec 11.3 fejezete (megfeleltetési tábla).

## A meglévő fixture-ök

| Fájl | Mi van benne | Mi nincs benne |
|---|---|---|
| `szabadsag-2026.csv`, `szabadsag-2026.json` | 1 projekt, 82 task, 18 szekció, 60 kész, kezdő- és határidő (dátum), követők, 2 egyedi mező a CSV-ben (`Jóváhagyva` választó, `Nap` szám) | altask, címke, leírás, időpontos határidő, több-projektes task, függőség; a JSON-export egyedi mezőt nem tartalmaz |

Álnevesítés (2026-11-28): minden név, e-mail, felhasználói gid és a workspace neve
következetesen cserélve (ugyanaz az ember mindenhol ugyanaz az álnév); a task- és projekt-gid-ek
eredetiek (az idempotencia-tesztekhez kellenek).

