# PHASE — M4 · Asana-import és export

**Cél:** a Venture Co Group összes Asana-projektje veszteségmentesen átjön, darabszámra egyezően;
az import idempotens és futásonként visszavonható; a projektek és a workspace exportálhatók.

**Scope-on kívül ebben a fázisban:** onboarding, élesítés (M5.3–M5.9); AI-hívás (v1-ben nincs).
A számlázás és a limitek (M5.1, M5.2) és az egész M6 backlogban (tulajdonosi döntés, 2026-11-28).
Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

**Olvasandó:** spec 11. fejezet teljesen · `docs/adr/0009`, `0010` · `docs/fixtures/asana/` ·
Figma 118:7908–118:9968 · `docs/venttask-fejlesztesi-terv.md` 10. fejezet.

## Csomagok

| # | Csomag | Prompt | Gate | Állapot |
|---|---|---|---|---|
| M4.1 | Importer-interfész, AsanaFileImporter (CSV + JSON), GenericCsv; detect (formátum, kódolás, elválasztó) | `docs/venttask-fejlesztesi-terv.md` 10. fejezet | venture-reviewer | ✅ kész (2026-11-28); Asana JSON (beágyazott altaskok, típusos mezők, több projekt, függőség), Asana CSV (fa a „Parent task”-ból, mezőtípus becslése), általános CSV oszlop-választással; UTF-8 / BOM / Windows-1250, `,` `;` tab `|`; egy importban legfeljebb 50 fájl presigned feltöltéssel, felismerés és 20 soros előnézet; varázsló 1–2. lépés, piszkozat saját címen, elvetés megerősítéssel; a valódi exporton tesztelve; Playwright öt nyelven. A Figma tokenes kártyája az M4.3-mal jön; fájlméret-korlát 50 MB (a Figma 100 MB-ot ír) |
| M4.2 | Ember- és mező-megfeleltetés, opciók, futás, jelentés, visszavonás | 10. fejezet | venture-reviewer | ✅ kész (2026-11-28); emberek e-mail szerint (meghívás csak választásra, a meghívott a csatlakozáskor kapja meg a taskjait), mezők típusválasztással vagy kihagyással; kész taskok (mind / 6 hónap / nyitottak), cél (új vagy meglévő projekt), láthatóság, eredeti dátumok, mérföldkő-címke, jelentés e-mailben (`venttask_import_report`); háttérfutás darabokban, élő állással és megszakítással; `external_refs` — újraimport 0 duplikátum; jelentés darabszám-egyezéssel, CSV-naplóval; visszavonás 7 napig (a létrehozottak a lomtárba, a „módosult azóta” száma a megerősítőben); értesítés nincs, taskonként egy „importálva” aktivitás; 10 000 task ~20 s; Playwright öt nyelven. A Figma „Szünet” gombja és az import állását mutató globális toast / Inbox-sor: követő |
| M4.3 | AsanaApiImporter (kommentek, csatolmányok, követők, függőségek), token-kezelés | 10. fejezet | venture-security | ✅ kész (2026-11-28); token: Asanánál ellenőrizve, `@venture/crypto-core`-ral lezárva csak az adott futásra (DEK a `VENTTASK_TOKEN_KEK` alatt, a futás az AAD), a végén / megszakításkor / feladáskor / elvetéskor és egy nap tétlenség után törölve; logban, kivételben, propban, sorban nem jelenik meg; a választott projektek pillanatképe a fájlos úttal közös megfeleltetésen, futáson, jelentésen, visszavonáson megy át; kommentek eredeti szerzővel („külső szerző”, „Asanából importálva”), csatolmányok csak az Asana hosztjairól, méretkorláttal, vírusellenőrzéssel, a külsők linkként; 429 → Retry-After; újrafutás az `external_refs` szerint folytat; venture-security review javítva. A csapatnév-előtag: követő |
| M4.4 | Export: projekt CSV/JSON, workspace-archívum | 10. fejezet | venture-reviewer | ✅ kész (2026-11-28); projekt CSV és JSON az Asana saját formáiban (aki látja a projektet; e-mail-cím csak adminnak; képlet szövegként; mindig letöltésként) — a valódi exporton oda-vissza: 82 / 60 kész / 57 határidő / 18 szekció egyezik; workspace-archívum háttérben (projektek, taskok, kommentek, tagok, címkék, mezők, csatolmánylista alkalmazáson belüli letöltési linkkel), kész → Inbox + e-mail, 7 napig letölthető, utána törlődik; az import vége is az Inboxba kerül; Beállítások · Import és export oldal; `RoleMatrixTest` `export.workspace`; Playwright öt nyelven |

Review-rend: fázisonként egy venture-reviewer (+ venture-security) a fázis végén.

## Nem felülírható ebben a fázisban

- Az import idempotens (`external_refs`), futásonként visszavonható, **értesítést nem küld** és
  taskonkénti aktivitás-sort nem ír (CLAUDE.md 8. szabály).
- Az Asana-token envelope-titkosítva él, a futás végén törlődik (siker és hiba ágon is); logban,
  kivételben, Inertia propban nem jelenik meg.
- Meghívó csak kifejezett választásra megy ki; újrafuttatás nem duplikál.
- Az importer csak az Asana ismert hosztjairól tölt le (SSRF); a csatolmányok átmennek a scanneren.

## Definition of Done (M4)

- [ ] a Venture Asana-projektjei dev környezetben importálva, 0 eltérés a darabszámokban (fixture: `docs/fixtures/asana/szabadsag-2026.*`; a teljes átállás az M5.8-ban)
- [ ] újraimport 0 duplikátum
- [ ] visszavonás tiszta
- [ ] 10 000 task fájlból ≤ 5 perc
- [ ] a `RoleMatrixTest` `import.run` és `export.workspace` cellái kitöltve
- [ ] `venture-security` jóváhagyta a token-kezelést
- [ ] `make check` zöld

A fázis végén: tag `m4`, ez a fájl átáll **M5**-re a `BACKLOG.md` alapján.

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
