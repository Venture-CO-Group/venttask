# PHASE — M2 · Együttműködés

**Cél:** a csapat a taskon belül beszél (komment, említés, reakció), fájlt csatol, értesítést kap
egy átívelő Inboxba és e-mailben, és bármit megtalál ⌘K-val.

**Scope-on kívül ebben a fázisban:** tagkezelés és meghívók (M3.1), egyedi mezők, naptár, import,
export, számlázás. Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

## Csomagok

| # | Csomag | Prompt | Gate | Állapot |
|---|---|---|---|---|
| M2.1 | Kommentek, említés, reakció, kitűzés, aktivitás (Tiptap JSON allowlist) | `docs/venttask-fejlesztesi-terv.md` 8. fejezet | venture-reviewer | ✅ kész (2026-11-27); leírás is; Playwright öt nyelven; a „mindenki a projektben” említés és a leírás-zárolás jelzése: M2.3 |
| M2.2 | Fájlok: `FileStorage` (Wasabi presigned multipart), `MalwareScanner`, állapotgép, kvóta | 8. fejezet (M2.2 közös promptrész) | venture-security | ✅ kész (2026-11-27); presigned PUT (multipart 250 MB fölött: követő), ventSec Null-driverrel (H7), Wasabi-bucket + CORS: H3; PDF-előnézet: követő |
| M2.3 | Értesítések, átívelő Inbox, beállítások, némítás | 8. fejezet | venture-security (átívelő izoláció) | ✅ kész (2026-11-27); követők, Inbox, beállítások, némítás, határidő-futás; e-mail kézbesítés (ventMail): M2.4; workspace-szintű felülírás: követő |
| M2.4 | ventMail-sablonok öt nyelven (meghívó, említés/hozzárendelés, napi összefoglaló) | 8. fejezet | venture-reviewer | ✅ kész (2026-11-27); értesítő levél + napi összefoglaló a címzett nyelvén, csendes órák, kommentcsokor, `docs/api/ventmail-templates.md`; ventMail-oldal: H4; meghívó-levél: M3.1 |
| M2.5 | Meilisearch, ⌘K (this / all workspaces), privát szűrés tokenben + utóellenőrzés | 8. fejezet | venture-security | ✅ kész (2026-11-27); ADR-0014; tenant token + DB-utóellenőrzés, ékezetfüggetlen, p95 6 ms (szerver); a Figma „This / All workspaces” chipjei helyett csoportok (az aktív workspace elöl, a többi külön) — a `VtCommandPalette`-nek nincs fejléc-slotja (venture-ui kérés: H22); emberek a palettán: M3.1 (tagoldal) |

Review-rend: fázisonként egy venture-reviewer (+ venture-security) a fázis végén.

## Definition of Done (M2)

- [ ] értesítés → Inbox p95 ≤ 3 s
- [x] keresés p95 ≤ 100 ms (szerveroldalon 6 ms; éles mérés a telepítés után)
- [x] nincs e-mail az outboxon és a `Mailer`-en kívül
- [x] fájl-állapotgép tesztelve mindkét scannerrel (Null + teszt-scanner: clean / infected / unscanned)
- [ ] `make check` zöld

A fázis végén: tag `m2`, ez a fájl átáll **M3**-ra a `BACKLOG.md` alapján.

## Előző fázis

**M1 · A mag — lezárva (tag `m1`, 2026-11-27).** PR #6, #8–#13. Fázisvégi venture-reviewer +
venture-security review javítva (PR #13). Élő szinkron 0,3–0,85 s, offline sor, Undo mindenhol,
ötnyelvű gyors felvétel, valódi Playwright-bejárás ventSSO-belépéssel. Nyitva (emberi DoD,
HUMAN-QUEUE H21): 5 fős moderált teszt (első task ≤ 60 s) és a Lista/Board/panel Figma-elfogadása;
éles Reverb-route: H20.
