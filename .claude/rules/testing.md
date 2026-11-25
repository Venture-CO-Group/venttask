---
paths:
  - "tests/**"
  - "app/Modules/*/Tests/**"
---
# Tesztek

- Teszt előbb: a teszt a változtatás előtt piros. A `->todo()` esetek elfogadási kritériumok —
  csak valódi teszttel válthatod ki, törölni tilos.
- Valódi PostgreSQL (`venttask_test`), nem SQLite.
- Minden új route bekerül a 404-bejáró tesztbe; minden új szerep×művelet a `RoleMatrixTest`-be.
- Pénz nincs, de idő van: határidő-teszt mindig időzóna-váltással is (Europe/Budapest, UTC,
  America/Mexico_City).
- A Playwright-folyamatok en + hu + de + ru + es nyelven futnak.
