# PHASE — M5 · SaaS-élesítés (számlázás nélkül)

> **Lezárva (2026-11-29), tag `m5`.** A fázisvégi review (venture-reviewer + venture-security) javításai: #48.
> Nyitva maradt, emberi lépés (nem blokkol): M5.8 átállás (H9), a DoD mérése élesben, a jogi
> szövegek felülvizsgálata (H8), a DE/RU/ES lektorálás (H5) és az élesítés tételei (H28, H35–H37).
> Következő fázis nincs kijelölve: a számlázás (M5.1, M5.2) és az M6 backlogban — a tulajdonos döntése.

**Cél:** a ventTask indulásra kész: új felhasználó végigvezetve indul, telefonon is jól használható,
minden állapotnak és hibának értelmes oldala van, akadálymentes és gyors, a Venture-család
szolgáltatásaihoz kötve, nyilvános nyitóoldallal; a Venture csapatai átállnak az Asanáról.

**Scope-on kívül:** a számlázás és a limitek (M5.1, M5.2) és az egész M6 backlogban (a tulajdonos
döntése, 2026-11-28) — addig minden workspace minden funkciót ingyen kap. AI-hívás nincs.
Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

**Olvasandó:** `docs/venttask-fejlesztesi-terv.md` 11. fejezet · spec 12. (onboarding), 13., 18–19.,
22. · `docs/venttask-uiux-terv.md` 5.11–5.12 · Figma a csomagoknál.

## Csomagok

| # | Csomag | Figma | Gate | Állapot |
|---|---|---|---|---|
| M5.3 | Onboarding: négy lépés, meghívott-ág, sablon + tanító taskok | 119:8795–119:9133, 115:5199 | venture-reviewer | ✅ kész (2026-11-28); 1. munkaterület neve és nyelve (a függő meghívó elöl, „meghívó-linkem van” beillesztés); 2. honnan indulsz (üres lap / Asana → import / más eszköz → import); 3. első projekt sablonból három tanító taskkal (kipipálás, áthelyezés, gyors felvétel) a létrehozó nyelvén; 4. csapat meghívása (kihagyható, meghívó-link másolás); a Saját napom emlékeztet, amíg egyedül vagy (eszközönként elrejthető); Playwright öt nyelven. A Figma URL-mezője (saját slug) és a csapatméret nincs a specben: nem épült meg |
| M5.4 | Mobil és PWA: fülsáv, lapok, húzás hosszú nyomásra, telepíthető | 122:11405–122:12114 | venture-reviewer | ✅ kész (2026-11-28); a fülsáv minden füle él: Projektek-oldal (`/w/{slug}/projects`, új projekt +), a + gyors felvétel alsó lapon a billentyűzet fölött, Inbox olvasatlan-jelvény, projekten belül a Projektek fül aktív; táblán telefonon egy oszlop tölti ki a képernyőt, pontsor („Folyamatban · 2 / 4”), hosszú nyomás (400 ms) emeli a kártyát, a korábbi húzás görgetés marad, koppintás megnyit, a képernyő szélén tartva oszlopot lapoz; telepíthető PWA: manifest + ikonok a design-csomag VtAppIcon-jából és tokenjeiből (`scripts/pwa-icons.mjs`), service worker csak a hash-elt buildet és az adatmentes `/offline` oldalt tárolja (API-t és adatos oldalt soha), kijelentkezéskor ürít; Playwright öt nyelven. Élesben a Caddy-konfignak a `/sw.js`-re `Cache-Control: no-cache` kell (a dev Caddyfile-ban benne van) |
| M5.5 | Állapot- és hibaoldalak: 404-ek, privát projekt, lejárt munkamenet, új verzió, skeleton | 121:9510–121:10592 | venture-reviewer | ✅ kész (2026-11-28); 404 / 403 / 500 / 503 az alkalmazás saját oldalán, öt nyelven, hivatkozási számmal (API-hívók JSON-t kapnak, más workspace erőforrása 404); lejárt munkamenet (401/419) → párbeszéd, új lapon bejelentkezés, az oldal és a begépelt szöveg marad; új build → „újratöltés, ha neked jó” toast (`X-Venttask-Version`); betöltéskor listaváz (Saját napom, Inbox, projektek); Playwright öt nyelven. Nem épült meg (szabály / backlog miatt): „privát projekt — hozzáférés kérése” (a 2. szabály szerint 404), „törölt task — visszaállítás” oldal, „csak olvasható workspace” (számlázás, backlog) |
| M5.6 | A11y (WCAG AA), teljesítmény-budgetek CI-ban, teljes biztonsági kör, mentés + heti visszaállítás-teszt | — | venture-security | ✅ kész (2026-11-28); **a11y:** saját WCAG 2.2 AA audit (`tests/e2e/support/a11y.ts`: név, alt, egyedi id, aria-hidden fókusz, lang, cím, main + h1, tabindex, kontraszt a festett háttéren, 24 px célterület) minden képernyőn, öt nyelven, asztalin és mobilon — zöld; a szöveges tartalom a tercier helyett szekunder tokent kap (a design-csomag tercier tokenje és a fehér az akcentuson AA alatt: H34); **teljesítmény:** oldalanként külön JS-darab, a nyelvi katalógus és a Tiptap-szerkesztő igény szerint töltődik (első látogatás 447 → ~190 kB gzip), csomagméret-őr a CI-ban (`scripts/check-bundle.mjs`), szerveroldali p95-budgetek Pestben (Saját napom ≤ 400 ms, task ≤ 150 ms, keresés ≤ 100 ms, Inbox ≤ 300 ms; tábla 500 taskkal és import már korábban), My Day LCP ≤ 1,2 s Playwrightban; **biztonság:** venture-security teljes kör — javítva: csak ellenőrzött e-mail (B1) és a meghívó-link nem nyit privát projektet, kijelentkezés a ventSSO-ban is + „Kijelentkeztél” oldal (S1), adatmentes offline oldal (S2), lekérdezés-kötések kiszűrése a logból (S3), ventSSO-oldali eltávolításkor a projekttagság is megy (S4), Inertia DevTools alapból ki (S5), értesítések 90 napos törlése (S6 része), CSV-fejléc formula-védelem (S7), pixelkorlát a bélyegképnél (S8), a meghívó-link nem marad az idempotencia-táblában (S9), projekt-adminnak más e-mail-címe csak owner/admin esetén (S10); utána lezárva (2026-11-29): H30–H33; **mentés:** visszaállítás-invariánsok (`deploy/restore-checks/venttask.sql`, CI-ben futtatva), a heti időzítő a venture-infrában: H29 |
| M5.7 | Család: ventHub read API, ventCookie a nyilvános oldalakon, ventSec audit-továbbítás | — | venture-security | ✅ kész (2026-11-29), élesítése emberi lépés: **ventSec:** a `venture-security-events` v0.2.0 (új `venttask` katalógus, 25 akció; csomaghiba-javítás: üres context = JSON-objektum) — az audit biztonsági sorai (tagság, szerep, meghívó, link, törlés, import, export, személyes adat, fióktörlés) VSES-eseményként ugyanabban a tranzakcióban; ingest-cím nélkül ki (H37); **ventCookie:** a betöltő a nyilvános oldalakon az első head-script, SRI-vel, a CSP csak ott engedi; „Cookie-beállítások” link; token nélkül semmi (H35); **ventHub:** belső olvasó API (`/api/internal/v1/users/{sub}/today`, `…/notifications`) szolgáltatás-tokennel, scope-pal, a személy saját munkaterületeiből — Null-ellenőrzővel zárva, amíg a ventHub nem él (H36) |
| M5.9 | Marketing landing belépési övezettel; öt nyelv; SSR, LCP ≤ 1,5 s | 124:12012, 125:12347, 125:12493 | venture-reviewer | ✅ kész (2026-11-29); szerveren renderelt Blade-oldal (app-bundle nélkül, csak a saját CSS-e), `/` a böngésző nyelvén, `/{en,hu,de,ru,es}` nyelvenként (hreflang, canonical); belépési övezet a navban, a hero-kártyában, a záró CTA-ban és mobilon ragadós sávban; állapotok: kijelentkezve / bejelentkezve (név + „ventTask megnyitása”) / meghívó-linkkel érkezve (meghívás elfogadása); meghívó-link beillesztése; bejelentkezett látogató a `/`-ről az appba (`/app`); ikonok a design-csomag glyphjeiből (`scripts/landing-icons.mjs`); ventCookie a landingon és a jogi oldalakon; ÁSZF / adatkezelés / DPA `/legal/{doc}/{locale}` (a tervezetek `resources/legal/`-ba költöztek, H8); Playwright öt nyelven asztalin és mobilon: WCAG-audit, nincs vízszintes görgetés, LCP ≤ 1,5 s. **Eltérés a Figmától:** az árak helyett „Az induláskor ingyenes” (a számlázás backlogban, a tulajdonos döntése) |
| M5.8 | Átállás: a Venture csapatainak éles importja, 2 hét párhuzamos futás, az Asana-fiókok lemondása | — | emberi | ☐ (H9) |

Review-rend: fázisonként egy venture-reviewer (+ venture-security) a fázis végén.

## Definition of Done (M5 = v1 kész, számlázás nélkül)

- [ ] a spec 22. sikerkritériumai mérve
- [ ] mind az öt nyelv 100% kulcslefedettség, 0 csonkolt felirat a DE/RU Playwright-képeken
- [ ] 0 workspace-ek közti szivárgás (bejárók, izolációs teszt)
- [ ] a Venture Asana-fiókjai kiváltva (emberi lépés: M5.8, H9)
- [ ] `HUMAN-QUEUE.md` üres vagy dátumozott
- [ ] `make check` zöld

A fázis végén: tag `m5`.

## A fázisvégi review után nyitva (M4)

- Ugyanaz a projekt más formátumban (pl. előbb CSV, aztán JSON) újraimportálva a taskokat a
  régi helyükön frissíti, de új, üres projektet is létrehoz (a CSV-ben nincs projektazonosító) —
  egy projektet egy formátumban érdemes behozni.
- A visszavonás a meglévő projektben létrehozott szekciókat és a futás meghívóit nem vonja vissza;
  a frissített taskok követőit, címkéit és mezőértékeit sem állítja vissza (ezeket csak hozzáadja).
- A munkaterület-archívum egyetlen JSON-ként épül a memóriában (nagy munkaterületnél streamelni kell).

## Az M4.4 nyitott követői

- Az export a projektek, taskok, mezők és kommentek tábláit közvetlenül olvassa (csak olvasás, RLS
  alatt) — modulonkénti Queries mögé kell kerülnie, mint a többi felsorolt nyers SQL-nek.
- A munkaterület-archívum a projektekhez nem tartozó privát taskokat nem tartalmazza (azok csak a
  saját gazdájuknak láthatók); a „···” projektmenüből még nem indítható export (csak a Beállításokból).

## Az M4.2 nyitott követői

- Futás közbeni „Szünet” (a Figmában van; a spec nem írja) — most csak megszakítás van.
- Az import állása globális toastban és az Inboxban, ha a varázsló be van zárva (spec 11.2/5) —
  most a varázsló élőben követi (saját csatorna + lekérdezés).
- Az Asana-csapatnév mint projektnév-előtag (csak az API-úton van csapat: M4.3).

## Az M3-ból áthozott követők

- Egyedi mezők: szűrés szabad szöveges, szám- és dátummezőre (tartomány); a mezők saját, ki-be
  kapcsolható listaoszlopa (spec 7.2); tömeges címkézés az alsó sávból és az `L` gyorsbillentyű.
- Modulhatár: nyers SQL más modul tábláira a `TaskSearchDocuments`-ben (comments, projects,
  project_members), az `EmptyTrash` / `PurgeTrash` projekt-törlésében és a `RekeyPositionsCommand`
  projekt-lekérdezésében — Contracts / Queries mögé kell kerülniük.
- ventSSO és a helyi adat részleges hibája (tag eltávolítása, szerepváltás, tulajdon átadása): a
  helyi tranzakció a ventSSO-hívás után zár; ha a commit elbukik, a tükör-szinkron hozza helyre —
  outbox-alapú kompenzáció nincs.
- Címkék szerkesztése utolsó-író-nyer (nincs `If-Match`).
- `DueTasks` egy futásban legfeljebb 20 000 taskot néz.
- Naptár: az Ütemezetlen fiókból billentyűvel a task megnyitásán és a határidő-választón át lehet
  ütemezni (közvetlen billentyűs „húzás” nincs).
- Egyedi ismétlődés (pl. kéthetente, több nap) csak API-n állítható.
- Kommentcsokor-levél idempotencia-kulcsa a csokor tartalmából (M2-ből).
- M2-ből: „Mindenki a projektben” említés, leírás-zárolás jelzése, multipart feltöltés 250 MB
  fölött, PDF-előnézet, workspace-szintű értesítés-felülírás, emberek a ⌘K palettán.

## Előző fázis

**M4 · Asana-import és export — lezárva (tag `m4`, 2026-11-28).** PR #33–#37. Fájlos import
(Asana CSV/JSON, általános CSV) hat lépéses varázslóval; megfeleltetés, futás háttérben élő
állással, jelentés darabszám-egyezéssel, visszavonás 7 napig, idempotens újraimport
(`external_refs`), értesítés nélkül; Asana-tokenes import kommentekkel, csatolmányokkal
(`@venture/crypto-core`, ADR-0010); export projekt CSV/JSON-ban és munkaterület-archívumként;
import- és export-vég az Inboxban. Fázisvégi venture-reviewer + venture-security review javítva
(PR #37): archívum csak a kérő láthatóságával és csak neki, privát célban nem csökken szerep,
visszavonás teljes, idempotens újrafutás, GDPR-megőrzés. 10 000 task kb. 20 s.

**M3 · Csapat és szerkezet — lezárva (tag `m3`, 2026-11-28).** PR #21–#28 + a fázisvégi review
javításai. Tagok, meghívók, meghívó-link, eltávolítás taskátadással, tulajdon átadása; teljes
szerepmátrix és vendég-bejáró; projektbeállítások és archiválás; címkék és hétféle egyedi mező;
ismétlődés és függőség; naptár; lomtár-felület; pozíciókulcsok újraszámozása.
Fázisvégi venture-reviewer + venture-security review javítva: a tag terhelését csak az látja, aki
eltávolíthatja (különben 404); taskátadás nem nyit meg privát taskot; az utolsó tulajdonos
védelme zárolás alatt; a meghívó elfogadása idempotens, és csak a meghívó még meglévő jogaival oszt
meg projektet; vendég nem lehet projektadmin; meghívó-korlát és újraküldési szünet; a link
domain-ellenőrzése hasonmás betűkre; e-mail-cím csak adminnak; végleges törlés a fájlok bájtjait
is felszabadítja; rejtett projekt mezője és értéke 404; rejtett függőség megmarad; az ismétlődés
a felhasználó időzónájában számol; érvényesítés előtt mindig láthatóság (mező-, címke-, meghívó-
és tag-útvonalak bejárva). A H24–H27 döntéseit a tulajdonos 2026-11-28-án jóváhagyta (a specen kívüli Figma-elemek
nem kellenek, a naptár így elfogadva, a ventSSO csak ellenőrzött címet ad, a review-döntések maradnak).

**M2 · Együttműködés — lezárva (tag `m2`, 2026-11-27).** PR #14–#20. Kommentek, említés, reakció,
kitűzés, aktivitás (Tiptap JSON allowlist); fájlok presigned feltöltéssel, scan-állapotgéppel,
kvótával; átívelő Inbox, beállítások, némítás; e-mailek és napi összefoglaló ventMailen (Null-driver,
H4); Meilisearch + ⌘K tenant tokennel és DB-utóellenőrzéssel (ADR-0014, p95 6 ms szerveroldalon).
Fázisvégi venture-reviewer + venture-security review javítva (PR #20): a feltöltött fájl a scan
után nem cserélhető, egy változás több értesítése nem ütközik, az összefoglaló ventMail-hibánál nem
vész el, a kiválasztott napok mentése, pending fájl nem tölthető le, privát projekt neve nem látszik
a kereső-chipben, az Inbox-számláló csak látható sorokat számol. Nyitva: H4 (ventMail élesítés),
H22 (⌘K fejléc-slot a venture-ui-ban), H23 (Meilisearch éles kulcsok). Élesben mérendő DoD:
értesítés → Inbox p95 ≤ 3 s.
