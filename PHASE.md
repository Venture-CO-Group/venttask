# PHASE — M3 · Csapat és szerkezet

**Cél:** a csapat maga kezeli a tagjait (meghívó, szerep, vendég, eltávolítás, tulajdon átadása),
a projektek beállíthatók és archiválhatók, a taskoknak egyedi mezőik, címkéik, ismétlődésük és
függőségeik vannak, és naptárban is látszanak; a lomtár kezelhető.

**Scope-on kívül ebben a fázisban:** Asana-import és export (M4), számlázás és élesítés (M5).
Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

## Csomagok

| # | Csomag | Prompt | Gate | Állapot |
|---|---|---|---|---|
| M3.1 | Tagok, meghívók, meghívó-link, eltávolítás, tulajdon átadása (+ meghívó-levél ventMailen) | `docs/venttask-fejlesztesi-terv.md` 9. fejezet | venture-security | ✅ kész (2026-11-27, PR #21); ventSSO kezdeményez/materializál, csak a címzett fogadhatja el, link domain-szűkítéssel (titkosítva tárolt token), visszavonás Undo-val, eltávolítás kötelező taskátadással, utolsó tulajdonos védve, audit; fertőzött fájlról értesítés; Playwright öt nyelven. A Figma „Deactivated” füle, „View profile”, „Manage project access”, „Export CSV” elemei nincsenek a specben: H24 |
| M3.2 | RoleMatrixTest teljes kitöltése, vendég-korlátozás | 9. fejezet | venture-security | ✅ kész (2026-11-27, PR #22); workspace-szerep × 13 művelet + projekt-szerep × 10 művelet; a többi cella a saját csomagjához címkézett todo (címkék M3.4, import M4.2, export M4.4, számlázás M5.1, workspace törlése M5); vendég-bejáró: projekt, szekció, task, komment, fájl minden útvonalon 404 |
| M3.3 | Projektbeállítások, archiválás | 9. fejezet | venture-reviewer | ✅ kész (2026-11-27); általános (leírással, sorba állított automatikus mentés), projekttagok és szerepeik (eltávolítás Undo-val, új cím vendégként hívva), szekciók (kész-oszlop, WIP), archiválás + visszaállító sáv, törlés Undo-val; Playwright öt nyelven. A Figma három kapcsolója és a projekt-szintű értesítés-fül nincs a specben: H24 |
| M3.4 | Egyedi mezők (7 típus), címkék | 9. fejezet | venture-reviewer | ✅ kész (2026-11-27), nyitott követőkkel; címkék (workspace-szintű, színes, törlés Undo-val, összevonás; vendég csak a vele megosztott projektek címkéit látja), egyedi mezők 7 típussal típusos oszlopokban (max. 20/projekt, opciók helyben szerkesztve, definíció másolása, törlés Undo-val, csomag nélkül csak olvasható), task-panel, lista- és board-chipek, címkeszűrő, Beállítások · Címkék, projektbeállítások mezőszerkesztője; Playwright öt nyelven. szűrés címkére és zárt értékkészletű mezőre, rendezés mező szerint; **Hátravan:** a mezők saját listaoszlopa, tömeges címkézés az alsó sávból, `L` gyorsbillentyű (lásd lent) |
| M3.5 | Ismétlődés (RRULE-részhalmaz), függőség | 9. fejezet | venture-reviewer | ✅ kész (2026-11-27); szigorú RRULE-részhalmaz (napi, heti napokkal, havi nap / n-edik / utolsó hétköznap, éves, INTERVAL); a következő példány kipipáláskor vagy kész-oszlopba húzáskor jön létre, előfordulásonként egyszer (`recur:{task}:{dátum}`); „erre vár” kör-ellenőrzéssel és óra-jelzéssel; az esedékességi értesítés a felelős saját napja és reggele szerint; Playwright öt nyelven. Tömeges kipipálás Undo-ja a már létrejött következő példányt nem törli (lásd lent) |
| M3.6 | Naptár (havi, heti, ütemezetlen) | 9. fejezet | venture-reviewer | ✅ kész (2026-11-27); havi és heti rács a határidő szerint (időpontos határidő a felhasználó időzónájában), kezdő- és határidős task sávként, húzás másik napra + billentyűs megfelelő (⌘/Ctrl + nyilak), napra kattintva gyors felvétel, Ütemezetlen fiók, csomag nélkül a fül jelzi; Playwright öt nyelven. A Figma-elfogadás emberi lépés (H25) |
| M3.7 | Lomtár felület | 9. fejezet | venture-reviewer | ✅ kész (2026-11-27); Beállítások · Lomtár: törölt feladatok és projektek (honnan, ki törölte, mikor jár le), visszaállítás, végleges törlés megerősítéssel (task: szerkesztő; projekt: projektadmin), lomtár ürítése (tulajdonos / admin, csak amit lát — más privát taskját soha); Playwright öt nyelven. A Figma „Comments” szűrője (törölt kommentek a lomtárban) nincs a specben: H24 |
| M3.8 | Pozíciókulcsok háttér-újrakulcsolása (ADR-0004) | — | venture-reviewer | ✅ kész (2026-11-27); `positions:rekey` hetente: csak a 200 karakternél hosszabb kulcsú listákat számozza újra, sorrendtartóan, listánként egy tranzakcióban, az írók advisory lockja alatt (projektlista, altaskok, privát lista, szekciók, Saját napom, egyedi mezők); a nyitott boardok újraolvassák magukat |

Review-rend: fázisonként egy venture-reviewer (+ venture-security) a fázis végén.

## Az M3.4 nyitott követői (a fázisvégi review előtt)

- Szűrés szabad szöveges, szám- és dátummezőre (tartomány) — ma címkére és a zárt értékkészletű
  mezőkre (választó, személy, jelölőnégyzet) lehet szűrni; rendezni minden mezőtípusra lehet.
- A projekt egyedi mezői saját, ki-be kapcsolható listaoszlopként (spec 7.2); most a „kártyán
  megjelenik” mezők chipként látszanak a cím mellett.
- Tömeges címkézés a többszörös kijelölés alsó sávjából (spec 7.2) és az `L` gyorsbillentyű (spec 12).
- A `TaskSearchDocuments` még nyers SQL-lel olvas más modul tábláit (comments, projects, project_members).

## Az M3.5 nyitott követői

- Kipipálás visszavonása (tömeges Undo, újranyitás) a már létrejött következő példányt meghagyja —
  döntés kell: törölje-e, ha még érintetlen.
- Egyedi ismétlődés (pl. kéthetente, több nap) csak API-n állítható; a felület a Figma hat
  előre megadott választását kínálja, a többit „Egyedi ismétlődés”-ként mutatja.
- Kommentcsokor-levél idempotencia-kulcsa a csokor tartalmából (az M2-ből áthozva, még nyitva).

## Az M2-ből áthozott követők

- „Mindenki a projektben” említés, leírás-zárolás jelzése, multipart feltöltés 250 MB fölött,
  PDF-előnézet, workspace-szintű értesítés-felülírás, emberek a ⌘K palettán.

## Definition of Done (M3)

- [ ] a `RoleMatrixTest` teljes és zöld (a hátralévő cellák az M3.4, M4, M5 csomagokkal telnek be)
- [x] vendég egyetlen nem megosztott erőforrást sem ér el (route-bejáró: `GuestWalkerTest`)
- [x] ismétlődő task dupla kattintásra sem duplikál
- [ ] Naptár a Figma szerint (megépítve; a vizuális elfogadás: H25)
- [ ] `make check` zöld

A fázis végén: tag `m3`, ez a fájl átáll **M4**-re a `BACKLOG.md` alapján.

## Előző fázis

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
