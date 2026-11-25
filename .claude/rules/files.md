---
paths:
  - "app/Modules/Files/**"
---
# Fájlok (ADR-0006)

- Feltöltés presigned URL-re, közvetlenül a böngészőből. A szerver fájlt nem proxyz.
- A tárolási kulcsban nincs eredeti fájlnév: `{workspace}/{task}/{file}` ULID-okkal.
- Letöltés mindig `Content-Disposition: attachment`, rövid életű URL, jogosultság-ellenőrzés után.
- Előnézet csak `clean` állapotú fájlhoz. `infected` fájl senkinek nem tölthető le.
- `FileStorage` és `MalwareScanner` interfész mögött; élő driver csak `*_LIVE` flaggel.
