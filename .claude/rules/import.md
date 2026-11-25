---
paths:
  - "app/Modules/Import/**"
  - "docs/fixtures/**"
---
# Import (ADR-0009, ADR-0010)

- Az import idempotens: minden entitás `external_refs` sort kap; újrafuttatás frissít, nem duplikál.
- Futásonként visszavonható 7 napig. Import közben nincs értesítés és taskonkénti aktivitás.
- Meghívás csak a felhasználó kifejezett választására.
- Az Asana-token envelope-titkosítva, csak a futás idejére; a futás végén (siker és hiba ágon is)
  törlődik. Logban, kivételben, Inertia propban nem jelenhet meg. venture-security 2. reviewer.
- Külső letöltés csak az Asana ismert hosztjairól (`config('venttask.asana.allowed_download_hosts')`).
- A tesztek a `docs/fixtures/asana` valódi exportjain futnak.
