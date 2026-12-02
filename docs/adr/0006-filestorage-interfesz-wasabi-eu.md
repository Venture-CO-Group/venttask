# ADR-0006 — FileStorage interfész, Wasabi EU

**Státusz:** elfogadva (Tamás, 2026-11-25)
**Dátum:** 2026-11-25

## Kontextus

A fájltárolás gazdája a ventVault; a ventTask v1-hez Wasabi S3 kell.

## Döntés

`FileStorage` interfész; v1-ben `WasabiS3Storage`, tesztben `FakeStorage`, dev-ben MinIO. Később `VentVaultStorage`, adatmigráció nélkül.

## Következmények

Időben korlátos kivétel az „egy képesség — egy gazda" alól.

## Kiegészítés — a fájl tulajdonosa (M7.2, 2026-12-02)

Egy `files` sor pontosan egy tulajdonoshoz tartozik: task (`task_id`), projekt-bejegyzés (`post_id`, M6.10) vagy
projekt-doksi (`doc_id`, M7.2). A szabályt a `files_one_owner_v2` CHECK (`num_nonnulls(task_id, post_id, doc_id) = 1`)
őrzi; a régi, kéttagú CHECK külön migrációban esett ki (lazító lépés). A doksi-fájl kulcsa `{workspace}/docs/{doc}/{file}`,
a többi szabály ugyanaz: presigned feltöltés, letöltés mindig attachment, előnézet és letöltés csak `clean` állapotban.
A doksi JSON-ja csak a fájl ULID-ját tárolja (kép: + alt ≤ 200), URL-t soha; a hivatkozás csak ugyanannak a projektnek a
doksi-fájljára oldódik fel. A fájl láthatóságát a doksi projektje dönti el (a lomtárban lévő doksié is, a duplikált oldal
miatt); a véglegesen törölt doksi (30 napos purge) és a véglegesen törölt projekt bájtjait a `DocFileBytes` kontraktus
engedi el a sorok előtt.
A lekerült (sehol — oldalon, megőrzött verzióban — nem hivatkozott) doksi-fájl 30 nap után eltávolítódik, bájtjai a szokásos 30 napos purge-dzsal mennek; addig a kvótába számít.
