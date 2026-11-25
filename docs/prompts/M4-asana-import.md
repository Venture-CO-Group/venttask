# M4 — Asana-import és export

**Ág:** `feat/m4-asana-import`

Másold be Claude Code-ba a repó gyökerében. Először PLAN-t kér, utána dolgozik.

```
Olvasd el: spec 11. TELJESEN; docs/adr/0009, 0010; docs/fixtures/asana/; Figma 118:7908–9968.

CÉL: a Venture Co Group összes Asana-projektje veszteségmentesen átjön, darabszámra egyezően.

TESZT ELŐBB:
- Importer contract-teszt: AsanaFileImporter (CSV + JSON), AsanaApiImporter, GenericCsvImporter
- detect: formátum, kódolás (UTF-8, UTF-8 BOM, Windows-1250), elválasztó; rossz fájl → érthető hiba
- a VALÓDI fixture-ökön: taskok, altaskok (tetszőleges mélység), szekciók, dátumok (idővel és
  anélkül), címkék, egyedi mezők típushelyesen; darabszám = forrás
- ember-megfeleltetés: e-mail-egyezés automatikus; meghívás csak kifejezett választásra
- IDEMPOTENCIA: ugyanaz a forrás kétszer → 0 új task, a módosultak frissülnek (external_refs)
- visszavonás: a futás minden létrehozott entitása törlődik; az azóta módosítottakról figyelmeztet
- import alatt nincs értesítés és nincs taskonkénti aktivitás-sor
- API: stories → kommentek eredeti szerzővel és időponttal; meg nem feleltetett szerző „külső
  szerző"; csatolmányok letöltve a FileStorage-ba és átmennek a scanneren; külső link linkként
- API-sebességkorlát: Retry-After tisztelete; megszakítás után checkpointból folytat
- a token envelope-titkosítva; a futás végén törölve (siker ÉS hiba ágon); logban, kivételben,
  Inertia propban nem jelenik meg (__debugInfo maszkol)
- SSRF: az importer csak az Asana ismert hosztjairól tölt le
- részleges hiba nem állítja meg a futást; a jelentés felsorolja
- 10 000 task fájlból ≤ 5 perc; a folyamat Reverb-en élő; a jelentés e-mailben a futtató nyelvén
- export: projekt CSV + JSON; workspace JSON-archívum háttérjobbal; újraimportálva darabszám-egyezés

TILOS: a token megőrzése; meghívó megerősítés nélkül; duplikálás újrafuttatáskor.

Írj PLAN-t, mielőtt kódot írnál. Várd meg a jóváhagyást.
```
