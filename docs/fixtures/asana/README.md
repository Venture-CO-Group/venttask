# Asana fixture-ök

Ide kerülnek a **valódi** Asana-exportok, amelyekre az import tesztjei épülnek (HUMAN-QUEUE H1).

1. Asanában 2–3 különböző projekt: legyen benne altask (2 szint), szekciók, egyedi mező (enum,
   szám, dátum), címke, kész és nyitott task, határidő idővel és anélkül, több projektben szereplő task.
2. Projekt menü ▾ → Export/Print → **CSV**, majd ugyanaz **JSON**-ban.
3. Fájlnév: `<projekt>.csv`, `<projekt>.json`.
4. Személyes adat kitakarása: nevek és e-mailek cseréje álnévre — **következetesen** (ugyanaz az
   ember mindenhol ugyanaz az álnév), mert az ember-megfeleltetést is ezen teszteljük.

A fixture-ök alapján frissül a spec 11.3 fejezete (megfeleltetési tábla).
