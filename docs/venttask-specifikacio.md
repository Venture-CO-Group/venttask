# ventTask — Master specifikáció

**Verzió:** 1.0 · **Dátum:** 2026-11-25 · **Owner:** Tamás (Venture Co Group)
**Domain:** `task.ventureco.app` (prod) · `dev.task.ventureco.app` (dev, `noindex` + Basic Auth)
**Réteg:** Product — a Venture ökoszisztémában ő birtokolja a **feladat- és projektkezelés** domaint
(taskok, boardok, napi teendők). Más app nem épít saját task-listát: a ventTask API-ját fogyasztja.

> Ez a ventTask kanonikus specifikációja. Platform-szintű kérdésekben a `venture-platform-spec.md`
> (v4.0) az erősebb hivatkozás. Kapcsolódó dokumentumok: `venttask-uiux-terv.md` + a Figma
> („Venture Apps — Unified UI v2", `26 · ventTask` oldal, 70 képernyő — node-térkép az UI/UX tervben) és `venttask-fejlesztesi-terv.md`.
> **A három együtt mozog: egyik sem módosul egyedül.**
>
> **Kutatási státusz.** Az Asana / monday.com / Trello funkciókép 2026-11-25-i webes áttekintésből
> és a termékek ismert működéséből származik. Az Asana export pontos oszlop- és mezőkészlete
> **[ellenőrizendő]** — az M0-ban egy valódi, a saját Asana-fiókból kiexportált CSV és JSON lesz a
> teszt-fixture (20.4).

---

## 0. Feltevések, amikkel ez a verzió készült

A kérdéseimből a domainre jött válasz (`task.ventureco.app`); a többit így vettem fel — bármelyik
egy mondattal átírható, a szerkezetet nem borítja:

| # | Kérdés | Feltevés |
|---|---|---|
| F1 | Név | **ventTask** (két t-vel, a `vent*` családminta szerint); kódnév / slug: `venttask` |
| F2 | Asana import | **fájl (CSV + JSON) és API-migrátor is** — a fájl-export nem tartalmaz kommentet és csatolmányt, a fiókok kiváltásához viszont ezek kellenek |
| F3 | Nézetek v1 | **Saját napom, Lista, Board, Naptár**. Timeline (Gantt) és Táblázat: M7 (backlog); az M6 swimlane-t, Workloadot és Dashboardot ad (23.3) |
| F4 | v1 extrák | **egyedi mezők, ismétlődő taskok, vendég-hozzáférés**. Automatizációk: M7 (backlog) |
| F5 | AI | v1-ben **nincs** AI (a ventSec ADR-0009 mintája); **Tamás döntése (2026-11-29): az M6.9 Claude-asszisztens a közös Venture AI-rétegen, csak tervet ad, ember hagyja jóvá (23.9, ADR-0016)** |
| F6 | Fájltárolás | **Wasabi EU S3** egy `FileStorage` interfész mögött; ventVault-driver később (időben korlátos kivétel, ADR-0006) |
| F7 | Nyelvek | **Tamás döntése (2026-11-25): HU, EN, DE, RU, ES — mind az öt a v1-ben**, nem fokozatosan (13.6) |
| F8 | Több workspace | **Tamás döntése (2026-11-25): első osztályú.** Egy fiók több workspace tagja lehet, eltérő szereppel; váltó, workspace-eken átívelő Saját napom és Inbox (5.5) |

---

## 1. Pozicionálás

### 1.1 Egy mondatban

**A ventTask a csapat napi teendőinek és projektjeinek helye: tíz másodperc alatt felvett task,
áttekinthető boardok, és semmi, amit be kellene tanulni.** Az Asana szerkezetét, a Trello
egyszerűségét és a monday.com vizuális státuszait gyúrja egybe — a három termék felesleges
rétegei nélkül.

### 1.2 Mit veszünk át, és mit hagyunk ki

| Forrás | Amit átveszünk | Amit kihagyunk (v1) |
|---|---|---|
| **Asana** | Saját feladataim (My Tasks) mint kezdőlap; projekt → szekció → task → altask; egy task több projektben; felelős + határidő mint két kötelezően látható mező; Inbox; egyedi mezők; követők | Portfolios, Goals, Workload, Forms, Rules, Timeline, státusz-riportok, AI Studio |
| **Trello** | Board-oszlopok húzással; kártya mint a task arca (címke, határidő, avatar, checklist-számláló); gyors kártya-felvétel az oszlop alján; meghívó-link | Power-Upok piactere, Butler, kártyaborítók, szavazás |
| **monday.com** | Színes státusz- és prioritás-pill, ami egy kattintással vált; csoportosított lista összecsukható csoportokkal; „személy" oszlop avatarokkal | Sokféle oszloptípus, dashboard-widgetek, docs, automatizáció-receptek, CRM-sablonok |

**A kihagyott funkciók nem „majd egyszer" tételek, hanem tudatos nem-célok**, amíg egy konkrét
ügyféligény nem indokolja őket (21. fejezet).

### 1.3 Kinek

| Szegmens | Méret | Miért ventTask |
|---|---|---|
| **Venture Co Group saját csapatai** (első ügyfél, dogfooding) | ~9 entitás | a meglévő Asana-fiókok kiváltása; egy belépés a többi Venture apphoz |
| Ügynökségek, kis szoftvercégek | 3–30 fő | ügyfelenként board, vendég-hozzáférés az ügyfélnek, EU-adattárolás |
| Civil szervezetek, pályázati projektek | 2–15 fő | ingyenes csomag, magyar felület, határidő-központú nézet |

### 1.4 Signature design elem: a lendületvonal

A Venture glow-line ventTask-variánsa a **lendületvonal** (momentum line). Világító hajszálvonal a
tartalom tetején, app-színe **napsárga `#FFE14D`** (`app/task`):

- **Saját napom**: a vonal a mai taskok készültségét mutatja — a kész rész fénylik, a hátralévő
  halvány. Task kipipálásakor egy fényimpulzus fut végig a vonalon a kész rész végéig (600 ms).
- **Projekt**: a vonal szekciónként szegmentált; a szegmens hossza a szekció taskjainak aránya, az
  utolsó („Kész") szegmens fénylik.
- 100%-nál egyszer teljes hosszában felfénylik. `prefers-reduced-motion` esetén statikus.

---

## 2. Vezérelvek

Ha egy funkció ütközik valamelyikkel, a funkció veszít.

1. **Tíz másodperc a task felvételéig.** Bárhonnan `Q` billentyű vagy a „+ Új task" gomb → cím,
   Enter. Felelős, határidő, projekt a címsorból is megadható (`@anna`, `holnap`, `#weboldal`), de
   egyik sem kötelező. Projekt nélküli task a saját, privát listára kerül.
2. **Egy task, több nézet.** A Lista, a Board és a Naptár ugyanannak az adatnak a vetülete. Nincs
   nézet-specifikus adat; amit az egyikben átírsz, a másikban azonnal látszik.
3. **A kezdőlap a saját napod, nem egy dashboard.** Belépés után azt látod, ami ma a tiéd.
4. **Beállítás nélkül működik.** Új projekt három szekcióval indul (Teendő · Folyamatban · Kész);
   minden más (egyedi mező, címke, szerepkör) opcionális és később hozzáadható.
5. **Visszavonás megerősítés helyett.** Törlés, archiválás, áthelyezés, tömeges művelet azonnal
   megtörténik, és egy toast 8 másodpercig **Visszavonás** gombot ad. Megerősítő dialógus csak
   visszafordíthatatlan műveletnél van (workspace törlése, import végleges elvetése).
6. **Optimista felület.** A művelet a kattintáskor megjelenik; a szerver válasza csak hiba esetén
   látszik (a változás visszaugrik, hibatoast mondja meg, miért).
7. **Bérlőizoláció bizonyítva.** Minden bérlői tábla PostgreSQL RLS alatt; más workspace erőforrása
   **404**, nem 403.
8. **Nincs bezárás.** Az import veszteségmentes és megismételhető; az export (CSV + JSON) minden
   csomagban elérhető.
9. **Egy képesség — egy gazda.** Identitás: ventSSO. Fizetés: ventPay. E-mail: ventMail. Consent:
   ventCookie. Vírusellenőrzés és audit-aggregálás: ventSec. A ventTask ezekből semmit nem épít újra.

---

## 3. Helye az ökoszisztémában

### 3.1 Amit birtokol

Projektek (boardok), szekciók, taskok, altaskok, címkék, egyedi mezők, kommentek, task-csatolmányok
metaadatai, a task-értesítések, a „Saját napom" és az Asana-import.

### 3.2 Amit fogyaszt

| Szolgáltatás | Mire | v1 | Megjegyzés |
|---|---|---|---|
| **ventSSO** | belépés (OIDC Auth Code + PKCE), **szervezetek = workspace-ek**, szervezeti szerepek, meghívók materializálása, M2M tokenek | **igen** | saját `users`/jelszó tábla **nincs**; a szerepek a `resource_access.venttask.roles` claimben. „ventTask kezdeményez, ventSSO materializál" (a ventHub mintája) |
| **ventPay** | előfizetés (ülésenkénti díj), entitlementek, számlák, fizetési mód | **igen** | fix, pénznemenkénti árak (HUF/EUR/USD); a számlát a ventPay állítja ki |
| **ventMail** | minden e-mail: meghívó, értesítés, napi összefoglaló, import-jelentés | **igen** | `Mailer` interfész, kizárólag ventMail kliens; saját SMTP tilos |
| **ventCookie** | consent a nyilvános oldalakon (landing, megosztott board) | **igen** | az appban csak feltétlenül szükséges süti van |
| **ventSec** | feltöltött fájlok vírusellenőrzése (scan API), audit-napló továbbítása | **igen** | Null-driver, amíg nem él: a fájl `unscanned`, csak letölthető, előnézet nincs |
| **Wasabi EU S3** | task-csatolmányok | **igen** | `FileStorage` interfész, presigned feltöltés közvetlenül a böngészőből (9. fejezet) |
| ventVault | a `FileStorage` végleges drivere | v1.1 | a váltás adatmigráció nélkül: a kulcsok és metaadatok változatlanok |
| ventHub | app-csempe, „mai taskjaim" számláló, értesítés-feed, közös kereső | v1 (read API) | a ventHub élesedésekor kapcsol be |
| ventSupport | jegyből task, task-link a jegyen | v1.1 | a ventTask API-n át |
| ventOS | belső feladatok; a ventOS **nem** épít saját taskmodult | v1.1 | read/write API service tokennel |
| ventPost / ventStudio | jóváhagyási és gyártási feladatok taskként | v1.1 | ugyanaz az API |
| Claude (közös AI-réteg) | altask-bontás, összefoglaló | v1.1 | v1-ben nincs AI |
| `@venture/design`, `@venture/ui`, `@venture/sdk` | tokenek, komponensek, OIDC/HTTP kliens | **igen** | saját design token tilos; hiányzó komponens a `venture-ui`-ba épül |

### 3.3 Amit nem tesz

Nem időnyilvántartó, nem számlázó, nem CRM, nem dokumentumszerkesztő, nem chat. Nem jegykezelő (az
a ventSupport). Nem erőforrás-tervező.

---

## 4. Fogalmak és hierarchia

```
Workspace (= ventSSO szervezet)
 └─ Projekt (= board)            láthatóság: workspace | privát
     └─ Szekció (= oszlop / csoport)
         └─ Task
             └─ Altask (a UI egy szintet hoz létre; az import mélyebbet is megőriz)
```

| Fogalom | Leírás |
|---|---|
| **Workspace** | egy ventSSO-szervezet. Egy felhasználó több workspace tagja lehet; váltó az oldalsáv tetején |
| **Projekt** | taskok gyűjteménye egy célra. Szín, ikon, leírás, alapértelmezett nézet. A „board" a projekt egyik nézete, nem külön entitás — a felületen a projektet **boardnak** is hívjuk, mert a felhasználók így keresik |
| **Szekció** | a projekt taskjainak csoportja; a Board nézetben oszlop, a Listában összecsukható csoport. Egy szekció megjelölhető „kész-oszlopnak": ide húzva a task kész lesz |
| **Task** | a munka egysége. Lehet projekt nélkül is (privát task) |
| **Altask** | task, aminek szülője van. Saját felelőse és határideje lehet |
| **Privát lista** | minden felhasználó saját, projekt nélküli taskjai; más nem látja — kivéve, akit felelősnek jelöl: ő látja és kipipálhatja (H18) |
| **Címke** | workspace-szintű, színes; több is lehet egy taskon |
| **Egyedi mező** | projekt-szintű extra mező (8.3) |

**Egy task több projektben.** Egy task több projekthez is tartozhat, projektenként külön
szekcióval és sorrenddel (`project_tasks` kapcsolótábla). Ez az Asana-import veszteségmentességéhez
kell; a felületen egyetlen menüpont („Hozzáadás másik projekthez").

---

## 5. Szereplők és jogosultságok (RBAC)

### 5.1 Workspace-szerepek (ventSSO-ból)

| Szerep | Ki | Mit tehet |
|---|---|---|
| **Tulajdonos** (`owner`) | aki a workspace-t létrehozta; pontosan egy, átadható | minden; számlázás, workspace törlése, tulajdon átadása |
| **Admin** (`admin`) | megbízott kezelők | tagok és meghívók, szerepek, minden projekt látása és kezelése, import, beállítások; számlázást lát, de a csomagot nem törli |
| **Tag** (`member`) | a csapat | projektet hoz létre; a workspace-láthatóságú projekteket látja és csatlakozhat; a privát projekteket csak meghívással |
| **Vendég** (`guest`) | külső ügyfél, alvállalkozó | **csak** azokat a projekteket látja, amikbe meghívták; projektet nem hoz létre, tagokat nem lát a közös projekteken kívül |

A szerep a ventSSO szervezeti tagságából jön (`resource_access.venttask.roles`), a ventTask csak
tükrözi (`workspace_members`), és a tokenfrissítéskor, illetve a ventSSO `membership.changed`
webhookjára szinkronizálja.

### 5.2 Projekt-szerepek (ventTask-ban)

| Szerep | Mit tehet a projektben |
|---|---|
| **Projekt-admin** | beállítások, szekciók, egyedi mezők, tagok és szerepeik, archiválás, törlés |
| **Szerkesztő** | task létrehozása, szerkesztése, áthelyezése, törlése; komment; fájl |
| **Hozzászóló** | komment és fájl; a saját magához rendelt task kipipálása; más nem |
| **Megtekintő** | csak olvas |

Aki a projektet létrehozza, projekt-admin. Workspace-admin és tulajdonos minden projektben
projekt-admin jogú. Workspace-láthatóságú projekthez a tag **szerkesztőként** csatlakozik (a
projekt beállításában módosítható alapértelmezés). A vendég alapértelmezése **hozzászóló**.

### 5.3 Jogosultsági mátrix (kivonat)

| Művelet | Tulajd. | Admin | Tag | Vendég |
|---|---|---|---|---|
| Számlázás, csomagváltás | ✔ | lát | – | – |
| Tag meghívása a workspace-be | ✔ | ✔ | ha engedélyezett (alap: igen) | – |
| Vendég meghívása projektbe | ✔ | ✔ | projekt-adminként | – |
| Szerep módosítása, tag eltávolítása | ✔ | ✔ (tulajdonost nem) | – | – |
| Projekt létrehozása | ✔ | ✔ | ✔ | – |
| Privát projekt látása meghívás nélkül | ✔ | ✔ | – | – |
| Címkék kezelése | ✔ | ✔ | ✔ | – |
| Import indítása | ✔ | ✔ | – | – |
| Workspace-export | ✔ | ✔ | – | – |
| Saját privát taskok | ✔ | ✔ | ✔ | ✔ |

A teljes mátrix `Policy` osztályokban él (egy osztály entitásonként), és táblázatos teszt fedi:
minden (szerep × művelet) cella egy teszteset. A jogosultság-ellenőrzés **szerveroldali**; a
felület csak elrejti, amit a szerver úgyis megtagadna.

### 5.4 Meghívás

1. **E-mailes meghívó**: egy vagy több cím, workspace-szerep (tag / vendég / admin), opcionálisan
   projektek és projekt-szerep. A ventTask a ventSSO-nál kezdeményezi a szervezeti meghívót; az
   e-mailt a ventMail küldi; elfogadáskor a ventSSO hozza létre a tagságot.
2. **Meghívó-link** (workspace-enként egy aktív): a linkkel regisztráló **tagként** csatlakozik;
   opcionális e-mail-domain szűkítés (`@ventureco.group`); bármikor visszavonható, újragenerálható.
3. **Függő meghívók** listája: újraküldés, visszavonás; lejárat 7 nap.
4. **Projektbe hívás**: meglévő tagot névre keresve; új címet megadva a fenti 1. folyamat indul,
   vendégként.
5. Ülés-limit (ventPay entitlement) elérésekor a meghívás nem bukik el: a felület megmondja, hány
   ülés van még, és felajánlja a bővítést. Vendég a csomag vendég-keretéig ingyenes.

Tag eltávolításakor a taskjai **megmaradnak**; a felelős mező kiürül, és az eltávolító választhat:
átadja valakinek az összes nyitott taskot, vagy felelős nélkül hagyja.

Ha a meghívott e-mail-címhez már tartozik ventSSO-fiók (más workspace-ben dolgozik), nem kell új
fiók: elfogadáskor a meglévő fiókja **egy újabb workspace-szel** bővül (5.5).

### 5.5 Több workspace

Egy ventSSO-fiók **tetszőleges számú workspace tagja** lehet, workspace-enként **más szereppel**
(pl. a saját cégében tulajdonos, egy ügyfélnél vendég, egy egyesületnél tag). A workspace egy
ventSSO-szervezet; a tagságot, a szerepet és a számlázást mind workspace-enként kezeljük.

| Téma | Szabály |
|---|---|
| **Aktív workspace** | az URL hordozza: `task.ventureco.app/w/{slug}/…`. Két böngészőfülön két workspace egyszerre nyitva lehet, nem írják felül egymást. Belépéskor az utoljára használt nyílik meg |
| **Váltó** | az oldalsáv tetején: workspace-ek listája (logó, név, a szerepem, olvasatlan-számláló), `G` majd `W` (a `⌘⇧W`-t a böngészők lefoglalják — H16), **+ Új workspace**, **Csatlakozás meghívó-linkkel**. A függő meghívók itt is megjelennek elfogadás/elutasítás gombbal |
| **Workspace-eken átívelő nézetek** | a **Saját napom** és az **Inbox** alapból **minden** workspace-em taskjait/értesítéseit mutatja, workspace-címkével (szín + rövid név); szűrővel egy workspace-re szűkíthető. A **kereső** alapból az aktív workspace-ben keres, egy kapcsolóval mindegyikben |
| **Minden más** | projekt, board, tagok, címkék, egyedi mezők, import, beállítások, számlázás — **mindig egy** workspace-hez tartozik; workspace-ek között nincs közös projekt, task nem mozgatható át (másolni lehet, v1.1) |
| **Elválasztás** | más workspace adata soha nem szivárog át: az átívelő nézetek csak azokból a workspace-ekből olvasnak, amelyeknek a felhasználó **aktív tagja**; vendégként csak a megosztott projektekből. A tag más workspace-eiről a többi tag semmit nem lát |
| **Személyes beállítások** | nyelv, időzóna, téma, értesítési alapbeállítás: **fiókszintű** (minden workspace-ben ugyanaz). Értesítési felülírás és némítás: workspace-enként |
| **Kilépés** | tag bármikor kiléphet egy workspace-ből (a tulajdonos csak átadás után); a taskjai a workspace-ben maradnak (5.4) |
| **Számlázás** | workspace-enként külön előfizetés a ventPay-en; egy ember két fizetős workspace-ben két ülést foglal (ez a piaci gyakorlat) |
| **Korlát** | ingyenes workspace-ből fiókonként legfeljebb 3 hozható létre (spam ellen); csatlakozni korlátlan számúhoz lehet |

---

## 6. Saját napom — a napi taskok

A kezdőlap. **Workspace-eken átívelő** (5.5): a fejléc szűrője „Minden workspace" (alap) vagy egy
kiválasztott workspace; minden sor workspace-címkét kap, ha egynél több workspace-em van. A gyors
felvétel az aktív workspace-be ír. Négy blokk, ebben a sorrendben:

| Blokk | Tartalom |
|---|---|
| **Lejárt** | a hozzám rendelt, lejárt határidejű nyitott taskok (csak ha van) |
| **Ma** | a mai határidejű taskok + amit kézzel a mai napra tettem |
| **Következő 7 nap** | napokra bontva |
| **Később / határidő nélkül** | összecsukva |

- **Gyors felvétel** a blokk tetején: cím + Enter; alapból a mai napra, hozzám rendelve, privát
  listára. A cím értelmezett részei: `holnap`, `péntek`, `dec 3`, `jövő hét` → határidő;
  `#projekt` → projekt; `@név` → felelős; `!` / `!!` / `!!!` → prioritás. A felismert részek
  chipként jelennek meg, egy kattintással visszavonhatók. Az értelmező **mind az öt nyelven**
  működik (HU `holnap`, EN `tomorrow`, DE `morgen`, RU `завтра`, ES `mañana`; nap- és hónapnevek,
  „jövő hét" megfelelői), a felhasználó nyelvén elsődlegesen, az angolt mindig elfogadva.
  Determinisztikus (nem AI), nyelvenkénti táblázatos teszttel.
- **„Ma csinálom"**: bármelyik hozzám rendelt task áthúzható vagy egy kattintással áttehető a Ma
  blokkba **a határidő módosítása nélkül** (`my_day_date` mező). Éjfélkor a ki nem pipált elemek a
  blokkban maradnak, „tegnapról" jelöléssel.
- Rendezés húzással a blokkon belül (felhasználónkénti sorrend).
- A fejlécben a nap összegzése: „7 taskból 3 kész", és a lendületvonal.
- **Napi összefoglaló e-mail** (opcionális, alap: be, 08:00 a felhasználó időzónájában): a mai és
  a lejárt taskok. ventMail-en megy.

---

## 7. Projektek és nézetek

### 7.1 Projekt

Név, szín, ikon, leírás, láthatóság (workspace / privát), alapértelmezett nézet, tagok, állapot
(aktív / archivált). **Sablonból** is létrehozható: Üres · Kanban (Teendő/Folyamatban/Kész) ·
Heti terv (H–P) · Ügyfélprojekt (Bejövő/Tervezés/Gyártás/Jóváhagyás/Kész) · Pályázat
(Előkészítés/Beadás/Megvalósítás/Elszámolás). Meglévő projekt duplikálható (taskokkal vagy
nélkülük) és sablonként elmenthető.

Kedvencek (csillag) az oldalsáv tetején; az oldalsáv projektlistája húzással rendezhető.

### 7.2 Lista nézet

Szekciónként csoportosított sorok. Oszlopok: pipa · cím (altask-számlálóval) · felelős · határidő ·
prioritás · címkék · a projekt egyedi mezői. Oszlopok ki-be kapcsolhatók és átméretezhetők
(felhasználónként megjegyezve). Sorban szerkesztés: cím, felelős, határidő, prioritás egy
kattintással. Új task: szekció alján „+ Task", vagy `Enter` egy soron állva. Többszörös kijelölés
(`Shift`/`⌘` + kattintás) → alsó műveletsáv: felelős, határidő, szekció, címke, törlés.

### 7.3 Board nézet

Szekció = oszlop. Kártyán: cím, címkék (színes pöttyök), határidő (lejártnál piros), prioritás,
altask-számláló (`2/5`), komment- és csatolmány-számláló, felelős avatar. Húzás oszlopon belül és
oszlopok között; oszlopok is húzhatók. Oszlop alján „+ Task". Oszlopfej: név, darabszám, menü
(átnevezés, kész-oszlopnak jelölés, WIP-limit, törlés). WIP-limit túllépésekor a darabszám
borostyán színű — nem tilt, csak jelez.

### 7.4 Naptár nézet

Havi és heti rács a határidők szerint. Task húzással másik napra tehető; a kezdő- és határidővel
is rendelkező task sávként jelenik meg. Napra kattintva gyors felvétel arra a napra. Határidő
nélküli taskok oldalsó „Ütemezetlen" fiókban, innen behúzhatók.

### 7.5 Szűrés, rendezés, csoportosítás

Minden nézetben: szűrő (felelős, határidő-tartomány, prioritás, címke, állapot, egyedi mező),
rendezés, és a Listában csoportosítás (szekció / felelős / határidő / prioritás). A beállítás
felhasználónként és projektenként megjegyződik. Gyorsszűrők egy kattintással: **Csak az enyém ·
Ezen a héten · Lejárt**. Elnevezett, megosztott mentett nézetek: v1.1.

### 7.6 Kereső és parancspaletta

`⌘K`: taskok, projektek, emberek és parancsok („Új projekt", „Tag meghívása", „Ugrás: Saját
napom", „Workspace váltása"). Alapból az aktív workspace-ben keres; „Minden workspace" kapcsolóval
az összes tagságomban (workspace-címkés találatok). Meilisearch, workspace-szűréssel; a privát projektek és privát taskok csak a
jogosultnak találhatók (a kereső-token szűrőt hordoz, a szerver utóellenőriz).

---

## 8. A task

### 8.1 Mezők

| Mező | Leírás |
|---|---|
| Cím | kötelező, max. 500 karakter |
| Leírás | formázott szöveg (félkövér, lista, checklist, link, kód, `@említés`); Tiptap-dokumentumként és kereshető sima szövegként tárolva |
| Állapot | nyitott / kész (`completed_at`, `completed_by`) |
| Felelős | **egy** személy (Asana-modell); további érintettek követők |
| Követők | értesítést kapnak; aki kommentel vagy akit említenek, automatikusan követő |
| Kezdő- és határidő | dátum, opcionálisan időpont; időzóna a workspace-é |
| Prioritás | nincs · alacsony · közepes · magas · sürgős |
| Címkék | több |
| Projekt(ek) és szekció | 0..n projekt |
| Altaskok | sorrenddel; a szülőn számláló |
| Függőség | „erre vár" (blokkolja) kapcsolat taskok között; a blokkolt task jelölést kap, ütemezési logika nincs |
| Ismétlődés | napi / heti (napok) / havi (nap vagy „utolsó péntek") / éves; kipipáláskor jön létre a következő példány |
| Csatolmányok | 9. fejezet |
| Egyedi mezők | 8.3 |

### 8.2 Task-részletek panel

Jobbról becsúszó panel (a mögötte lévő nézet látható marad), `Esc` zárja, saját URL-je van
(megosztható). Fent a mezők, alatta leírás, altaskok, csatolmányok, lent a **kommentek és az
aktivitás** egy idővonalon (szűrhető: csak kommentek / minden). Minden mezőváltozás aktivitás-sor
(ki, mit, miről mire, mikor).

**Kommentek**: formázott szöveg, `@említés`, fájl, szerkesztés és törlés a szerzőnek (a törölt
komment helye megmarad „törölve" jelöléssel), emoji-reakció. Komment kitűzhető a panel tetejére.

### 8.3 Egyedi mezők

Projekt-szinten definiálva, típusok: **szöveg · szám · egyszeres választó (színes opciók) ·
többszörös választó · dátum · személy · jelölőnégyzet**. Maximum 20 mező projektenként. Mező
másolható másik projektbe (definíció, nem érték). Az érték `task_field_values` sorban, típusos
oszlopokban tárolódik — nem JSON-blobban —, hogy szűrhető és rendezhető legyen.

### 8.4 Ismétlődő taskok

A szabály RRULE (RFC 5545) részhalmaza. A következő példány **a kipipáláskor** jön létre (nem
előre), az új határidővel, az altaskok és a leírás másolatával, kommentek nélkül. Idempotens
kulccsal védve (`recur:{task_id}:{occurrence_date}`): dupla kattintás vagy újrapróbált kérés nem
hoz létre két példányt.

### 8.5 Törlés és archiválás

A törölt task 30 napig a **Lomtárban** van (visszaállítható), utána véglegesen törlődik a
csatolmányaival együtt. Projekt archiválása: csak olvasható, a keresőből alapból kiszűrve,
visszaállítható.

---

## 9. Fájlok (Wasabi EU S3)

- **Feltöltés**: húzással a taskra, a kommentbe, vagy a csatolmány-gombbal; több fájl egyszerre.
  A böngésző **presigned URL-re** tölt közvetlenül a Wasabira (nagy fájlnál multipart); a ventTask
  szervere a fájlt nem proxyzza. A feltöltés állapota toastban és a csatolmány-soron látszik.
- **Tárolás**: privát bucket (`venttask-<env>`), kulcs: `{workspace_ulid}/{task_ulid}/{file_ulid}`;
  az eredeti fájlnév csak a metaadatban van, a kulcsban nem. Bucket-szintű titkosítás (SSE),
  verziózás be, nyilvános hozzáférés tiltva.
- **Letöltés**: rövid életű (5 perc) presigned URL, jogosultság-ellenőrzés után, mindig
  `Content-Disposition: attachment`.
- **Előnézet**: képekhez szerveroldalon generált, újrakódolt bélyegkép (EXIF nélkül); PDF első
  oldala. Más típusnál ikon. Előnézet csak **tiszta** (`clean`) fájlhoz készül.
- **Vírusellenőrzés**: a feltöltés lezárásakor a ventSec scan API-ja; állapotok: `pending` →
  `clean` | `infected` (a fájl karanténba kerül, a feltöltő és az adminok értesítést kapnak) |
  `unscanned` (ha a ventSec nem elérhető — letölthető figyelmeztetéssel, előnézet nélkül,
  később újrapróbálva).
- **Korlátok** (entitlement): fájlméret (ingyenes 25 MB, fizetős 250 MB), workspace-tárhely
  (16. fejezet). Tiltott kiterjesztések listája adatként (`.exe`, `.bat`, …).
- **Kvóta-túllépés**: az új feltöltés áll le világos üzenettel; meglévő fájl nem törlődik.
- A `FileStorage` interfész (`presignUpload`, `completeUpload`, `presignDownload`, `delete`,
  `copy`) mögött v1-ben `WasabiS3Storage`, tesztben `FakeStorage`, később `VentVaultStorage`.

---

## 10. Értesítések és Inbox

| Esemény | In-app | E-mail (alap) |
|---|---|---|
| Hozzám rendeltek egy taskot | ✔ | ✔ |
| Megemlítettek | ✔ | ✔ |
| Komment egy követett taskon | ✔ | összevonva (15 perc) |
| Követett task kész / újranyitva / határideje változott | ✔ | – |
| Holnap lejár / ma lejár / lejárt a taskom | ✔ | napi összefoglalóban |
| Meghívtak projektbe | ✔ | ✔ |
| Import elkészült / hibával állt meg | ✔ | ✔ |

- **Inbox**: időrendi lista **minden workspace-emből** (workspace-címkével, szűrhető), olvasatlan-jelöléssel; elemenként „kész" (archivál) és „később"
  (halasztás holnapra); „mind olvasott". Az elemre kattintva a task-panel nyílik az Inboxon belül.
- **Beállítások** felhasználónként: eseménytípusonként in-app / e-mail; napi összefoglaló ideje;
  projektenként némítás. Saját műveletről nem megy értesítés.
- **Kézbesítés**: `notification_outbox` sor az esemény tranzakciójában, worker küldi, levezetett
  idempotens kulccsal (`notify:{event_id}:{user_id}:{channel}`). E-mail kizárólag ventMail-en.
- **Élő frissítés**: Reverb. Böngésző-push és mobil push: v1.1.

---

## 11. Asana-import

Cél: a meglévő Asana-fiókok kiváltása úgy, hogy a csapat hétfőn a ventTaskban ott folytatja, ahol
pénteken az Asanában abbahagyta.

### 11.1 Két út

| | **A) Fájl-import** | **B) API-migrátor** |
|---|---|---|
| Forrás | az Asanából projektenként kiexportált **CSV** vagy **JSON** | Asana személyes hozzáférési token (PAT) |
| Áthozza | task, altask, szekció, felelős, dátumok, leírás, címkék, egyedi mezők, kész-állapot | minden, amit az A), **plusz kommentek, csatolmányok, követők, függőségek, több-projektes tagság** |
| Mikor jó | gyors, token nélkül; archivált projektekhez | a fiók teljes kiváltásához |
| Korlát | komment és csatolmány **nincs** a fájlban; a CSV lapos (az altask a „Parent task" oszlopból áll össze) | az Asana API sebességkorlátja miatt nagy workspace-nél órákig futhat |

A JSON gazdagabb a CSV-nél (típusos egyedi mezők, beágyazott altaskok, azonosítók), ezért a
varázsló ezt ajánlja; a CSV-t is elfogadja, mert azt mindenki ki tudja exportálni.

### 11.2 A varázsló lépései

1. **Forrás**: fájlok behúzása (több projekt egyszerre, fájlonként egy projekt) vagy Asana-token
   megadása és a projektek kiválasztása listából.
2. **Felismerés**: formátum (Asana CSV / Asana JSON / általános CSV), kódolás, elválasztó, sorok
   és oszlopok száma; előnézet az első 20 sorból.
3. **Megfeleltetés**:
   - **Emberek**: az Asana-felelősök (név + e-mail, ha van) → meglévő tag (e-mail-egyezés
     automatikus) · meghívás · „felelős nélkül". Senki nem kap meghívót megerősítés nélkül.
   - **Oszlopok / mezők**: ismert Asana-oszlopok automatikusan; az ismeretlenekből egyedi mező
     lesz (típusjavaslattal), vagy kihagyható.
   - **Szekciók, címkék**: létrejönnek; meglévő azonos nevűvel összevonhatók.
4. **Beállítások**: kész taskok importálása (igen / csak az utolsó N hónap / nem); cél: új projekt
   vagy meglévő; értesítések **némítva** az import alatt (alap: igen).
5. **Futtatás**: háttérjob, élő folyamatjelző (Reverb), a varázsló bezárható — a folyamat toastban
   és az Inboxban követhető.
6. **Jelentés**: létrehozott projektek, taskok, altaskok, kommentek, fájlok száma; figyelmeztetések
   (pl. „14 tasknál a felelős nem volt megfeleltetve"); letölthető napló (CSV).

### 11.3 Megfeleltetés: Asana → ventTask

| Asana | ventTask | Megjegyzés |
|---|---|---|
| Workspace / Organization | Workspace | a cél a már létező ventTask workspace |
| Team | – | projektnév-előtagként megőrizhető (opció) |
| Project | Projekt | szín, leírás, nézet-alapértelmezés (board → Board) |
| Section / Column | Szekció | sorrenddel |
| Task | Task | cím, leírás (HTML → Tiptap), kész-állapot és időpontja, létrehozás ideje |
| Subtask (tetszőleges mélység) | Altask | a mélység megmarad |
| Assignee | Felelős | 11.2/3 szerint |
| Collaborators / Followers | Követők | csak megfeleltetett tagok |
| Start date / Due date (+idő) | Kezdő- / határidő | |
| Tags | Címkék | színnel, ha a forrás adja |
| Custom fields | Egyedi mezők | enum → választó, number → szám, text → szöveg, date → dátum, people → személy |
| Dependencies | Függőség | csak B) úton megbízható |
| Multi-homing | `project_tasks` | csak B) úton és JSON-ból |
| Stories (comments) | Kommentek | **csak B)**; eredeti szerző és időpont megőrizve, „importálva" jelöléssel |
| Attachments | Csatolmányok | **csak B)**; letöltve és a Wasabira feltöltve; külső linkek (Drive, Dropbox) linkként |
| Likes, Milestone/Approval típus | – | a mérföldkő címkeként („Mérföldkő") megőrizve |
| Rules, Forms, Portfolios, Goals | – | nem importáljuk; a jelentés felsorolja |

Ha egy komment szerzője nincs megfeleltetve, a komment az eredeti névvel, tag nélküli
„külső szerző" jelöléssel jelenik meg — nem íródik át másra.

### 11.4 Szabályok

- **Megismételhető.** Minden importált entitás kap egy külső hivatkozást (`external_refs`:
  `source=asana`, `external_id=<gid>`). Ugyanazt a forrást újra importálva **frissít, nem
  duplikál** — így lehet egy próbaimport után, az átállás napján „delta" importot futtatni.
- **Visszavonható.** Egy import-futás 7 napig egy művelettel visszavonható: minden, amit az a
  futás hozott létre, törlődik (ami azóta módosult, arról a felület figyelmeztet).
- **Nem küld értesítést** és nem ír aktivitás-sort taskonként; egyetlen „Importálva az Asanából"
  aktivitás kerül a taskra.
- **A token nem marad nálunk.** Az Asana PAT a futás idejére, envelope-titkosítva tárolódik
  (`@venture/kms`), a futás végén (siker vagy hiba) törlődik; logba, hibajelentésbe nem kerül.
- **Sebességkorlát**: az Asana API percenkénti korlátját a kliens tiszteletben tartja
  (`Retry-After`), a futás megszakítás után folytatható (checkpoint projektenként és taskonként).
  **[ellenőrizendő]**: a korlát aktuális értéke csomagonként.
- **Részleges hiba nem bukás.** Egy hibás task vagy letölthetetlen csatolmány a jelentésbe kerül,
  a futás folytatódik.
- Az import **minden csomagban ingyenes** és korlátlan — ez a termék belépési pontja.

### 11.5 Egyéb források

Általános CSV (oszlop-megfeleltetéssel) — v1. Trello board JSON és monday.com Excel-export — v1.1,
ugyanazon az `Importer` interfészen (`detect`, `preview`, `plan`, `run`).

### 11.6 Export

Projektenként CSV és JSON; workspace-szinten teljes JSON-archívum (taskok, kommentek, metaadatok)
+ a csatolmányok listája letöltési linkekkel. Háttérjob, a kész fájl e-mailben és az Inboxban.

---

## 12. Onboarding

1. Belépés ventSSO-val. Ha a felhasználónak nincs workspace-e: név megadása → létrejön a ventSSO-
   szervezet és a ventTask workspace.
2. **Egy kérdés**: „Honnan jössz?" — *Üres lappal kezdek* · *Asanából költözöm* (→ import) ·
   *Meghívtak* (ha van függő meghívó, ez az alap).
3. Üres lappal: első projekt sablonból (7.1), három minta-task, amik a kipipálást, a húzást és a
   gyors felvételt tanítják — és maguk is kipipálhatók.
4. „Hívd meg a csapatod" — kihagyható; a Saját napom tetején halvány emlékeztetőként marad, amíg
   egyedül vagy.

Cél: a regisztrációtól az első saját taskig **60 másodperc**.

---

## 13. Felület, toastok, mozgás

A részleteket a `venttask-uiux-terv.md` és a Figma rögzíti; itt a szerződés lényege.

### 13.1 Felületi váz

Unified UI v2 `AppShell`: 248 px oldalsáv (workspace-váltó · Saját napom · Inbox · Kedvencek ·
Projektek · alul Tagok, Beállítások) + topbar (morzsa, `⌘K` kereső, értesítés, avatar) + tartalom.
Sötét téma, kizárólag `@venture/design` tokenek. Mobilon (≤ 768 px) alsó navigáció: Ma · Projektek
· + · Inbox · Én; a Board vízszintesen lapozható oszlopokkal.

### 13.2 Toast-rendszer

| Típus | Mikor | Viselkedés |
|---|---|---|
| **Siker + Visszavonás** | törlés, archiválás, áthelyezés, tömeges művelet, kipipálás az Inboxból | 8 s, visszaszámláló csíkkal; hover megállítja |
| **Siker** | mentés, meghívó elküldve, link másolva | 4 s |
| **Információ** | „Anna épp szerkeszti", új verzió érhető el | 6 s vagy művelet-gombig |
| **Figyelmeztetés** | kvóta 90%, ülés-limit közel, `unscanned` fájl | 8 s, művelet-gombbal |
| **Hiba** | sikertelen mentés (a változás visszaugrott), jogosultság, hálózat | nem tűnik el magától; „Újra" gomb |
| **Folyamat** | fájlfeltöltés, import, export | százalékkal; kész állapotban sikerré alakul |

Jobb alsó sarok, legfeljebb 3 látszik egymás fölött (a többi „+2" számlálóba vonva), mobilon alul
teljes szélességben az alsó navigáció fölött. `role="status"` (hiba: `role="alert"`), billentyűzetről
elérhető, a Visszavonás `⌘Z`-re is működik, amíg a toast látszik. Azonos típusú, gyors egymásutáni
műveletek egy toastba vonódnak („3 task áthelyezve").

### 13.3 Mozgás

Tokenek: `instant 80 ms` · `fast 140 ms` · `base 200 ms` · `slow 320 ms` · `ease-out
cubic-bezier(.2,.8,.2,1)` · `ease-in-out cubic-bezier(.4,0,.2,1)` · `spring` (húzás elengedése).
Kulcs-interakciók: kipipálás (pipa kirajzolódik, a cím áthúzódik, a sor 320 ms után elhalványul és
összecsukódik), kártya felemelése és ledobása, task-panel becsúszása, toast be- és kilépése,
lendületvonal-impulzus, skeleton-betöltés. Minden mozgás csak `transform` és `opacity`;
`prefers-reduced-motion` esetén áttűnés vagy semmi.

### 13.4 Billentyűk

`Q` gyors felvétel · `⌘K` paletta · `G` majd `M` Saját napom / `I` Inbox · `Space` kipipálás ·
`Enter` megnyitás · `Esc` bezárás · `A` felelős · `D` határidő · `L` címke · `T` Saját napomhoz · `1–3` nézetváltás (ha nincs task
fókuszban) · `1–4` prioritás (fókuszált tasknál) · `G` `W` workspace-váltás ·
`?` súgó.

### 13.5 Akadálymentesség

WCAG 2.1 AA: kontraszt ≥ 4,5:1, teljes billentyűzetes kezelés (a húzásnak billentyűs megfelelője
van: `⌘↑/↓`, `⌘←/→`), fókuszgyűrű, képernyőolvasó-címkék, `lang` attribútum a felület nyelvére.

### 13.6 Többnyelvűség (HU · EN · DE · RU · ES)

Mind az öt nyelv **a v1 indulásakor kész**, és mindegyik teljes értékű: nincs „fél-lefordított"
képernyő. A forrásnyelv az angol kulcskészlet; a magyar szövegeket magyarul írjuk, nem fordítjuk.

| Terület | Szabály |
|---|---|
| **Nyelv kiválasztása** | fiókszintű (a ventSSO profil `locale` claimje); első belépéskor a böngésző nyelve, ha az öt közül való, különben EN. Váltó: a topbar nyelvjelzője és a Beállítások → Profil; a váltás oldalújratöltés nélkül hat |
| **Mi fordítódik** | a teljes felület, az e-mailek (ventMail sablonok nyelvenként), a toastok, a hibaüzenetek, a projekt-sablonok neve és minta-taskjai, az import-varázsló és -jelentés, a súgó és a billentyű-lap, a nyilvános landing |
| **Mi nem** | a felhasználói tartalom (taskok, kommentek, projektnevek) — az marad, ahogy írták |
| **E-mail nyelve** | a **címzett** fiók-nyelve; ha a címzettnek még nincs fiókja (meghívó), a meghívó nyelve, amit a meghívó a küldéskor választhat (alap: a workspace alapnyelve) |
| **Üzenetformátum** | ICU MessageFormat: többes szám (az orosz három alakja: 1 / 2–4 / 5+), nem, változók. Összefűzött mondatdarab tilos; minden mondat egy kulcs |
| **Formátumok** | dátum, idő, szám, relatív idő (`Intl`) a felhasználó nyelve szerint; a hét kezdőnapja nyelvi alapértékből (H vagy V), felülírható; 24 órás idő alapból, kivéve EN-US-nál felajánlva a 12 órást |
| **Hossz** | a német szöveg ~30%-kal, az orosz ~20%-kal hosszabb az angolnál — a komponensek ezt csonkítás nélkül bírják (gomb- és oszlopfej-szöveg sortörése, tooltip a csonkolt címkén); a Figma tartalmaz egy DE és egy RU képernyőt a terheléshez |
| **Betűkészlet** | az Inter és a JetBrains Mono tartalmaz cirill jeleket; a **Space Grotesk** cirill-támogatása **[ellenőrizendő]** — ha hiányzik, orosz felületen a címsorok az Interre esnek vissza (`:lang(ru)` szabály a `@venture/design`-ban), ezt a `venture-design` repóban oldjuk meg, nem appszinten |
| **Kereső** | Meilisearch nyelvfüggetlen tokenizálással; cirill és ékezetes kereső-teszt (`ő`→`o`, `ß`→`ss`, `ё`→`е`) |
| **Minőségkapu** | CI-ellenőrzés: minden kulcs mind az öt nyelvben megvan, nincs üres érték, a változók egyeznek (`check:i18n`); pszeudo-lokalizációs mód (`?locale=xx`) a csonkolások kiszúrására; fordítási forrás: `lang/{hu,en,de,ru,es}/*.json` a repóban, a gépi előfordítás (DeepL) után anyanyelvi átnézés a DE/RU/ES szövegekre **[ellenőrizendő: lektor]** |
| **Jobbról balra** | nem cél (az öt nyelv mind balról jobbra ír) |

---

## 14. Valós idejű együttműködés

Reverb-csatornák: `workspace.{id}` (projektlista, tagság), `project.{id}` (task-változások,
jelenlét), `task.{id}` (kommentek, gépelésjelző), `user.{id}` (Inbox, toastok). Minden csatorna
privát, szerveroldali jogosultság-ellenőrzéssel.

- **Jelenlét**: a projekt fejlécében az éppen ott lévők avatarjai; a task-panelen „Anna is nézi".
- **Ütközés**: mezőnkénti utolsó-írás-nyer, verziószámmal; ha valaki más közben módosította
  ugyanazt a mezőt, a felület az új értéket mutatja és információs toast jelzi. A leírás
  szerkesztése v1-ben **zárolás-jelzéses** („Anna épp szerkeszti") — valós idejű közös
  szövegszerkesztés (CRDT) v1.1.
- **Sorrend**: a taskok pozíciója tört indexelésű (`position` szöveges kulcs), így a húzás egyetlen
  sort ír, és két egyidejű húzás nem rontja el egymást.
- **Offline**: a kapcsolat megszakadásakor sáv jelzi; a közben végzett műveletek sorba állnak és
  visszatéréskor lefutnak (rövid kiesésre; teljes offline mód nem cél).

---

## 15. Adatmodell

### 15.1 Táblák modulonként

| Modul | Táblák |
|---|---|
| Platform | `audit_logs` (append-only), `feature_flags`, `idempotency_keys`, `outbox` |
| Tenancy | `workspaces` (ventSSO `org_id`, `slug`, `default_locale`), `workspace_members` (ventSSO `sub`, szerep-tükör, `last_seen_at`), `invitations` (`locale`), `invite_links` |
| Accounts | `user_profiles` (ventSSO `sub` — platform-szintű, nem bérlői: `locale`, `timezone`, `week_start`, `last_workspace_id`, `ui_prefs`) |
| Projects | `projects`, `project_members`, `sections`, `project_templates`, `favorites`, `view_preferences` |
| Tasks | `tasks` (önhivatkozó `parent_id`), `project_tasks` (task ↔ projekt, szekció, `position`), `task_followers`, `task_dependencies`, `task_recurrences`, `my_day_entries`, `trash` |
| Fields | `labels`, `task_labels`, `custom_fields`, `custom_field_options`, `task_field_values` |
| Collaboration | `comments`, `comment_reactions`, `mentions`, `activities` |
| Files | `attachments` (kulcs, méret, MIME, `scan_status`, `storage_driver`), `upload_sessions` |
| Notifications | `notifications`, `notification_preferences`, `notification_outbox`, `digest_runs` |
| Import | `import_runs`, `import_sources`, `import_mappings`, `import_items` (naplósor entitásonként), `external_refs` |
| Export | `export_runs` |
| Billing | `subscriptions_mirror`, `entitlements`, `usage_counters` |
| Search | (Meilisearch indexek: `tasks`, `projects`, `comments`) |
| Api | `api_tokens` (M7), `webhook_endpoints`, `webhook_deliveries` |
| **M6 (tervezett, nem épült)** | Accounts: `user_out_of_office`, `oauth_connections`, `push_subscriptions`, `calendar_feeds`, `inbound_addresses` (platform-szintű, `sub`-ra kulcsolva). Projects: `project_folders`, `sidebar_preferences`, `project_status_updates`. Tasks: `task_reminders`, `time_entries`, `recent_items`, `member_capacity`. Collaboration: `project_posts`, `project_docs`, `project_doc_versions`, `file_pins`. Projects / Collaboration: `forms`, `form_submissions`. Files: `drive_links`. Tenancy: `workspace_integrations`. Platform: `ai_requests`. Oszlopok: `tasks.type`, `approval_status`, `follow_up_of`, `cover_file_id`, `estimate_minutes`; `projects.folder_id`, `status`, `card_defaults`; `user_profiles` profilmezők + `profile_version`. A pontos séma a `PHASE.md` Fázis-PLAN-jében; a `favorites` és a `project_templates` itt már szerepelt, M6.1 / M6.5 építi |

### 15.2 Kulcsdöntések

- **ULID** elsődleges kulcs mindenhol.
- **RLS minden bérlői táblán**: `workspace_id` + policy `current_setting('app.workspace_id')`
  alapján; az alkalmazás DB-szerepe nem `BYPASSRLS`. Reflexiós teszt: minden tábla vagy
  platform-allowlisten van, vagy policy van rajta.
- **Több workspace és RLS.** A kérés két kontextus egyikében fut:
  (a) **workspace-scoped** (`/w/{slug}/…` és `/api/v1/w/{slug}/…`) — `SET LOCAL app.workspace_ids`
  egyetlen elemmel; (b) **személyes, átívelő** (Saját napom „minden", Inbox, átívelő keresés) —
  `app.workspace_ids` a felhasználó **aktív** tagságainak listája, a szerveroldalon a ventSSO-
  tagságból számolva, sosem a kliens által küldve. A policy mindkettőre ugyanaz:
  `workspace_id = ANY(current_setting('app.workspace_ids')::text[])`. Teszt: két workspace, a
  felhasználó csak az egyik tagja → az átívelő végpontok a másikból egyetlen sort sem adnak vissza,
  nyers SQL-lel sem.
- **Projekt-láthatóság második rétegként** az alkalmazásban (Policy + globális scope): a privát
  projekt és a privát task a workspace-en belül is csak a jogosultnak látszik; kontrakt-teszt
  minden route-ra.
- **`project_tasks`** hordozza a szekciót és a sorrendet — a `tasks` táblán nincs `section_id`.
- **Tört indexelésű `position`**; időnkénti újrasúlyozás háttérjobbal.
- **Soft delete** a taskokon, projekteken, kommenteken (`deleted_at`), 30 napos végleges törléssel.
- **`activities`** append-only; ebből épül a task-idővonal és az audit-export.
- **Outbox** minden domain eventre, értesítésre és kimenő webhookra.
- **Időpontok UTC-ben**, megjelenítés a felhasználó időzónájában; az „egész napos" határidő dátum
  típus (nem időbélyeg), hogy időzónaváltáskor ne csússzon el.
- **Pénzt a ventTask nem kezel** — a díjszámítás a ventPay-ben történik; itt csak entitlement-
  tükör van.

### 15.3 Kapcsolatok (lényeg)

```
workspaces 1─n workspace_members
           ├─n projects 1─n sections
           │            ├─n project_members
           │            ├─n custom_fields 1─n custom_field_options
           │            └─n project_tasks n─1 tasks
           ├─n tasks 1─n tasks (altask)
           │        ├─n comments ─n mentions
           │        ├─n attachments
           │        ├─n task_field_values
           │        ├─n task_labels n─1 labels
           │        ├─n task_followers
           │        ├─n task_dependencies
           │        └─n activities
           ├─n notifications
           └─n import_runs 1─n import_items ─ external_refs
```

---

## 16. Csomagok és entitlementek (javaslat, ventPay-ben véglegesítendő)

Az árazási egység az **ülés** (tulajdonos + adminok + tagok), **workspace-enként** (5.5). A vendég a
keretig ingyenes. Minden csomagban mind az öt nyelv elérhető.

| | **Free** | **Team** | **Business** |
|---|---|---|---|
| Ár / ülés / hó (nettó, éves fizetéssel) | 0 | **1 990 Ft · 5 € · 6 $** | **3 990 Ft · 10 € · 11 $** |
| Ülések | max. 5 | korlátlan | korlátlan |
| Projektek | 5 aktív | korlátlan | korlátlan |
| Nézetek | Saját napom, Lista, Board | + Naptár | + Naptár (+ Timeline, Táblázat a v1.1-ben) |
| Egyedi mezők | – | ✔ | ✔ |
| Ismétlődő taskok | ✔ | ✔ | ✔ |
| Vendégek | 2 | 10 | korlátlan |
| Privát projektek | – | ✔ | ✔ |
| Tárhely | 2 GB | 10 GB / ülés | 50 GB / ülés |
| Fájlméret | 25 MB | 250 MB | 250 MB |
| Lomtár-megőrzés | 30 nap | 30 nap | 90 nap |
| Asana-import, export | ✔ | ✔ | ✔ |
| Audit-napló export, API-tokenek, webhookok | – | – | ✔ (v1.1) |

A piaci belépő árak (2026-11): Trello ~5–6 $, Asana ~11 $, monday.com 12–14 $ ülésenként —
**[ellenőrizendő]** a végleges árazás előtt. A ventTask a Team csomaggal a Trello sávjában, az
Asana fele áron pozicionál.

**Entitlement-kulcsok** (a ventPay az egyetlen forrás, `subscription.changed` webhookra frissül):
`seats.max`, `projects.active.max`, `guests.max`, `storage.gb`, `file.max_mb`,
`views.calendar`, `custom_fields.enabled`, `private_projects.enabled`, `trash.retention_days`.

**Túllépés:** soha nem zárunk ki senkit a saját adataiból. Lefelé váltáskor a kereten felüli
projektek **csak olvashatók** lesznek (a tulajdonos választja ki, melyek maradnak aktívak), a
taskok nem vesznek el. Ha a ventPay nem elérhető, az utolsó ismert entitlement érvényes 72 órás
türelmi idővel („fails open").

14 napos Team-próbaidő bankkártya nélkül; lejáratkor Free-re vált.

---

## 17. API és webhookok

Gépi leírás: `docs/api/openapi.yaml`.

| Felület | Prefix | Auth |
|---|---|---|
| App API (Inertia + JSON) | `/api/v1` | ventSSO session / Bearer, workspace-scope |
| Family-internal | `/api/internal/v1` | ventSSO `client_credentials` service token (ventHub, ventOS, ventSupport) |
| Bejövő webhookok | `/webhooks/{ventsso,ventpay,ventmail,ventsec}` | HMAC-aláírás, idempotens |
| Nyilvános API személyes tokennel | `/api/v1` | v1.1 |

Útvonal-séma: a **személyes, átívelő** végpontok `/api/v1/me/…` alatt; minden más
workspace-scoped: `/api/v1/w/{workspace}/…` (az alábbi listában a rövidség kedvéért a `w/{workspace}`
előtag elhagyva).

```
GET    /api/v1/me/workspaces                  tagságaim (szerep, olvasatlan, függő meghívók)
POST   /api/v1/me/workspaces                  új workspace (ventSSO-szervezet létrehozása)
POST   /api/v1/me/invitations/{id}/accept | /decline
DELETE /api/v1/me/workspaces/{id}             kilépés
GET    /api/v1/me/day?workspace=all|{id}      Saját napom (blokkokra bontva)
GET    /api/v1/me/inbox?workspace=all|{id}
PATCH  /api/v1/me/profile                     nyelv, időzóna, hét kezdőnapja
POST   /api/v1/tasks                          létrehozás (Idempotency-Key)
PATCH  /api/v1/tasks/{id}                     mezők; If-Match verzió
POST   /api/v1/tasks/{id}/complete | /reopen
POST   /api/v1/tasks/{id}/move                { project_id, section_id, before|after }
POST   /api/v1/tasks/bulk                     tömeges művelet
GET    /api/v1/projects  /  POST  /  PATCH /{id}  /  POST /{id}/archive
GET    /api/v1/projects/{id}/tasks?view=list|board|calendar&filter…
POST   /api/v1/projects/{id}/sections  /  PATCH /sections/{id}  /  POST /sections/{id}/move
GET    /api/v1/tasks/{id}/comments  /  POST
POST   /api/v1/uploads                        presigned feltöltés indítása
POST   /api/v1/uploads/{id}/complete
GET    /api/v1/attachments/{id}/download      302 presigned URL-re
GET    /api/v1/inbox  /  POST /inbox/{id}/archive  /  POST /inbox/read-all
GET    /api/v1/members  /  POST /invitations  /  DELETE /invitations/{id}  /  PATCH /members/{id}
POST   /api/v1/imports  /  POST /imports/{id}/mapping  /  POST /imports/{id}/run  /  POST /imports/{id}/undo
POST   /api/v1/exports
GET    /api/v1/search?q=
POST   /api/v1/undo/{token}                   a toast Visszavonás gombja
```

**Kötelező viselkedés:** workspace-scope (más workspace erőforrása **404**), cursor-lapozás,
`Idempotency-Key` minden nem-idempotens POST-on, `If-Match` a task-módosításon (ütközés: `409` az
aktuális állapottal), egységes hibaformátum (`{ message, errors, code }`), `402` entitlement-
túllépés, `422` validáció, `429` rate limit.

**Kimenő webhookok (v1.1):** `task.created` · `task.updated` · `task.completed` · `task.deleted` ·
`comment.created` · `project.created` · `member.joined`. HMAC-SHA256
(`X-VentTask-Signature`), exponenciális újrapróba.

**Belső domain eventek:** `TaskCreated`, `TaskUpdated`, `TaskCompleted`, `TaskReopened`,
`TaskMoved`, `TaskDeleted`, `CommentPosted`, `UserMentioned`, `AttachmentScanned`,
`MemberJoined`, `ImportFinished`. Modulok egymást csak `Domain\Contracts`-on, domain eventen vagy
`Application\Queries`-en át érik el.

---

## 18. Biztonság, GDPR, megőrzés

- **Szerepek**: a workspace adatai tekintetében az **ügyfél az adatkezelő**, a ventTask
  üzemeltetője adatfeldolgozó (DPA az ÁSZF részeként). **[ellenőrizendő]**: a szerződő Venture CO
  entitás (a ventPay-nél a számlakibocsátó a Venture CO Scribers Kft.).
- **Alfeldolgozók**: Vultr (EU), Wasabi (EU), a ventMail infrastruktúrája (OVH EU).
- **Alkalmazásbiztonság**: RLS + Policy + 404-szemantika; titkok csak env-ben; az Asana-token
  envelope-titkosítva, a futás végén törölve; webhook-aláírás kötelező; rate limit felhasználónként
  és IP-nként; a formázott szöveg szerveroldalon sémára szűrve (Tiptap JSON allowlist — HTML-t nem
  tárolunk és nem renderelünk nyersen); SSRF-védelem az import külső letöltéseinél (csak az Asana
  ismert hosztjai); fájl: méret- és típuskorlát, vírusellenőrzés, mindig `attachment` letöltés.
- **Személyes adat** nem kerül sima szövegként logba (azonosítót logolunk).
- **Audit**: minden admin-művelet, szerepváltás, meghívás, import, export, törlés `audit_logs`
  sorral; a ventSec felé továbbítva.
- **Érintetti jogok**: felhasználói adatexport; fiók törlésekor a név a taskokon és kommenteken
  „Törölt felhasználó"-ra cserélődik, a tartalom a workspace-é marad.
- **Megőrzés**: lomtár 30/90 nap; aktivitás és audit 24 hónap; értesítések 90 nap; import-napló
  90 nap; workspace törlése után 30 nap export-ablak, utána végleges törlés a Wasabiról is.
- **Mentés**: napi PostgreSQL dump Wasabi EU Object Lock bucketbe, 30 nap; **heti
  visszaállítás-teszt**.
- **Review gate-ek**: minden PR `venture-reviewer` (más kontextus); hitelesítés,
  jogosultság, RLS-policy, token-kezelés: `venture-security` második reviewer; fő
  folyamatok: Playwright.

---

## 19. Teljesítmény és üzemeltetés

| Metrika | Budget |
|---|---|
| Saját napom első megjelenés (p95, meleg) | ≤ 400 ms szerver + ≤ 1,2 s LCP |
| Board 500 taskkal megnyílik (p95) | ≤ 600 ms szerver |
| Task létrehozása (p95) | ≤ 150 ms |
| Húzás → más kliensen látszik (p95) | ≤ 1 s |
| Keresés (p95) | ≤ 100 ms |
| Értesítés → Inboxban látszik (p95) | ≤ 3 s |
| Import: 10 000 task fájlból | ≤ 5 perc |
| Lista / Board 2 000+ taskkal | virtualizált görgetés, 60 fps |

**Konténerek:** `app` (PHP-FPM) · `horizon` · `scheduler` · `reverb` · `postgres` (PG17) · `redis`
· `meilisearch` · `caddy`. A **Products boxon** fut (a négyszintű prod-felosztás szerint), saját
adatbázissal és DB-szereppel.

**Sorok:** `default` · `notify` (< 60 s) · `import` (hosszú, külön worker, bérlőnkénti
párhuzamosság-korláttal) · `files` (bélyegkép, scan) · `search` (indexelés) · `maintenance`.

**Monitorozás:** `/up`, `/up/integrations` (ventSSO, ventPay, ventMail, ventSec, Wasabi), Horizon
sorkésés-riasztás, dead-man switch a napi összefoglalóra és az ismétlődő taskokra.

---

## 20. Nyitott döntések és ellenőrizendők

### 20.1 Nyitott döntések

| # | Kérdés | Javaslat |
|---|---|---|
| D1 | Név: ventTask vagy venTask | ventTask (F1) |
| D2 | Csomagárak | 16. fejezet; a Venture saját csapatai után 3–5 külső csapattal validálva |
| D3 | A vendég számítson-e ülésnek a keret fölött | igen, fél áron — vagy keret fölött tiltás; a ventPay-jel együtt döntendő |
| D4 | A ventOS és a ventSupport „Projects" áttérése a ventTask API-ra | igen, a v1.1-ben; addig nem építünk bennük új taskfunkciót |
| D5 | Szerződő / adatfeldolgozó entitás | a ventPay-jel azonos |
| D6 | Nyilvános, csak olvasható board-megosztás linkkel | M7 (backlog) |

### 20.2 Ellenőrizendő tények (M0.1)

1. Az Asana projekt-CSV és -JSON export pontos szerkezete **saját exportból** (oszlopnevek, a
   szekció jelölése, altask-beágyazás, egyedi mezők, dátumformátum) — ez lesz a fixture.
2. Az Asana API sebességkorlátja és a csatolmány-letöltés módja (ideiglenes URL-ek élettartama).
3. A ventSSO szervezeti API állapota (meghívó kezdeményezése, `membership.changed` webhook,
   szerepek a tokenben) — a v1.3 scope része; ha a ventTask M1-re nem él, Null-driverrel indulunk.
4. A ventPay ülésalapú előfizetés (mennyiség-változás, arányosítás) támogatása.
5. A ventSec scan API szerződése.
6. Wasabi: multipart presigned feltöltés CORS-beállítása, Object Lock a mentés-bucketen.
7. A versenytárs-árak a végleges árazás előtt.

---

## 21. Nem-célok (v1)

> **M6 (2026-11-29, 23. fejezet) behúzza** az alábbiak közül: űrlapok, dashboardok, időnyilvántartás,
> munkaterhelés-nézet, dokumentumok / wiki, AI-funkciók (csak az M6.9 asszisztens), e-mailből task. A többi
> (Timeline, Táblázat, automatizáció, valós idejű szövegszerkesztés, nyilvános API / webhook, Trello- és
> monday-import) M7 backlog; a v2 Vászon csak gyűjtés.

Timeline/Gantt, Táblázat nézet, automatizációs szabályok, űrlapok, dashboardok és riportok,
időnyilvántartás, munkaterhelés-nézet, portfóliók és célok, dokumentumok/wiki, chat, valós idejű
közös szövegszerkesztés, AI-funkciók, natív mobilapp (a webapp reszponzív és PWA-ként telepíthető),
nyilvános API-tokenek és kimenő webhookok, Trello- és monday-import, e-mailből task, SSO-n kívüli
belépés, on-premise.

**Soha:** saját felhasználó- és jelszókezelés; saját e-mail-küldés; saját fizetési réteg; a
felhasználók tevékenységének rejtett megfigyelése (képernyőidő, „aktivitás-pontszám").

---

## 22. Sikerkritériumok (v1)

| Kritérium | Mérőszám |
|---|---|
| Első task | medián ≤ 60 s a regisztrációtól |
| Asana-kiváltás | a Venture Co Group összes Asana-projektje importálva, 0 elveszett task (darabszám-egyezés a jelentésben), a csapat 2 héten belül nem nyitja meg az Asanát |
| Napi használat | az aktív tagok ≥ 60%-a hetente legalább 3 napon kipipál vagy létrehoz taskot |
| Többnyelvűség | mind az öt nyelv 100% kulcslefedettséggel; 0 csonkolt felirat a DE/RU Playwright-képernyőképeken |
| Több workspace | 0 workspace-ek közti szivárgás az átívelő végpontokon (izolációs teszt) |
| Megbízhatóság | 0 bérlők közti adatszivárgás; 0 elveszett módosítás az ütközés-teszteken |
| Sebesség | a 19. fejezet budgetjei teljesülnek |
| Konverzió | próbaidő → fizető ≥ 10% a külső csapatoknál |

---

## 23. v1.1 (M6) — élesüzemi javítások és munkaeszközök

> **A tulajdonos döntése (2026-11-29).** A fázis scope-ját a `docs/prompts/M6-v1.1.md` rögzíti; a régi
> M6-backlog **M7** néven marad, kivéve a webes pusht (M6.7) és a Claude AI-asszisztenst (M6.9).
> Ez a fejezet **felülírja** az F3 / F4 / F5 feltevést és a 21. fejezet nem-céljainak azt a részét,
> amit az M6 behúz (jelölve lent). **Állapot: egyik csomag sem épült meg még** (a táblák és végpontok
> a 15., 17. fejezetben a megvalósításig „M6, nem épült” jelzést kapnak).
> A tíz nem felülírható szabály ebben a fázisban is érvényes; egyetlen kivétel a scope-bővítés.
> A Figma frame-ek „Dev notes” blokkjai kötelező elfogadási kritériumok (UI/UX terv 11. fejezet).

### 23.0 M6.0 — Hibajavítások (B1–B13)

A tulajdonos 2026-11-29-i élesbeli hibái. Mindegyikhez előbb piros teszt (Vitest vagy Playwright).

| # | Elvárt viselkedés (a hiba oka a fejlesztési terv 12.0-ban) |
|---|---|
| B1 | Favicon (`favicon.ico` 16/32/48, `favicon.svg`, `icon-32.png`) minden nyilvános és app-oldalon, 200-as válasszal |
| B2 | A teleportált felületek (`VtMenu`, `VtPopover`) betűtípusa, színe, háttere a body-tokené |
| B3 | Az @említés-lista ugyanazt a menüstílust és pozicionálást kapja, mint a `VtMenu` |
| B4 | Link a kommentben: inline popover a kijelölés fölött; csak `http(s)` és `mailto`; ⌘K a szerkesztőben. Natív `prompt` / `alert` / `confirm` a teljes kódbázisban tilos |
| B5 | „New task” a projektben az aktuális nézet első csoportjába (szekció nélkül: „No section”) vesz fel, a panel megnyílik, a cím fókuszban és kijelölve; Lista, Board, Naptár |
| B6 | A task-panel mezői közös kétoszlopos rácsban (fix ikon + címke oszlop, egyforma értékoszlop-kezdet); a hosszú DE / RU címke tör, nem tolja el az értéket |
| B7 | A workspace-menü (Members, Import, Settings) valódi link `aria-current`-tel; az Import „nem elérhető” állapota marad |
| B8 | A workspace-váltó lenyílója teleportál, `--vt-z-overlay`; minden eleme kattintható |
| B9 | Jobb klikk: közös `ContextMenu` felület (a `VtMenu` stílusa, almenük), Shift+F10 / menü billentyű; szövegmezőben és szerkesztőben a natív menü marad. A tartalom: 23.2 |
| B10 | Melléklet: egy env-család (`FILES_S3_*`), a régi `WASABI_*` elavult alias figyelmeztető loggal; kikapcsolt / hiányos konfigurációnál érthető állapot öt nyelven, feltöltési hibánál hibatoast; `php artisan venttask:files:check` (bucket, presign, CORS-preflight az `APP_URL` originről, CSP `connect-src`). A driver-váltás élesben emberi lépés |
| B11 | A logó és a név együtt link a Saját napomra (`/w/{slug}`) |
| B12 | Kézi oldalsáv-összecsukás (gomb + `[`), a 64 px-es rail-mód 24 px ikonokkal és tooltippel; felhasználónként és eszközönként megmarad; a workspace-váltó és a projektlista rail-módban is használható |
| B13 | Avatar-gomb a topbar keresőmezője mellett (a menü: 23.1) |

### 23.1 M6.1 — Shell, fiók és személyes beállítások

**Avatar-menü:** név + e-mail + „Out of office” jelzés; Set out of office; Profil és beállítások
(modál); Nyelv (öt nyelv, váltás újratöltés nélkül); Téma (sötét / világos / rendszer);
Billentyűparancsok (`?`); „Fiók a ventSSO-ban” (külső link); Kijelentkezés. A bal alsó felhasználói sáv
ugyanezt nyitja.

**Beállítás-modál** (bal oldali fülek; mobilon teljes képernyős lap): Profil · Megjelenés ·
Értesítések · Out of office · Billentyűparancsok · Integrációk · Adataim. A „My account” és a régi URL-ek
a modálra irányítanak.

| Fül | Tartalom |
|---|---|
| Profil | fotó, teljes név, megjelenített név, beosztás, részleg, rövid bemutatkozás |
| Megjelenés | nyelv, időzóna, dátumformátum, a hét első napja, téma, sűrűség (kényelmes / tömör), toast-időtartam (a visszavonható toast legalább 8 s), mozgás csökkentése |
| Értesítések | a meglévő beállítás + böngésző-értesítés, „ne zavarj” idősáv, összefoglaló gyakorisága (23.7) |
| Out of office | kezdet, vége, üzenet, opcionális helyettes |
| Integrációk | saját naptár-feed, saját e-mail-cím a taskhoz, saját Google-fiók (23.8) |
| Adataim | a meglévő „My data” |

**Out of office:** az avatar jelzést kap; felelős-választáskor és @említéskor figyelmeztetés („X
szabadságon van …-ig, helyettes: Y”); a hozzá érkező értesítések az Inboxba mennek, a napi összefoglaló
kihagyja.

**Profil: forrás a ventSSO (1 képesség — 1 gazda).**
- ventSSO-ba író mezők: név, megjelenített név, fotó, nyelv, időzóna, beosztás, részleg. A ventTask a
  `user_profiles` tükröt tárolja, nem igazságot.
- Új kontraktus-metódus: `IdentityDirectory::updateProfile(string $sub, array $fields, string $idempotencyKey)`
  (Fake + Null a teszthez; az élő driver a ventSSO Admin / Account API-ját hívja).
- Optimista felület: siker után frissül a tükör; hibánál visszaugrik, hibatoast; If-Match a profil
  verzióján. Más felhasználó profilja nem írható.
- Fotó: ha a ventSSO fogad képfeltöltést, oda megy; ha nem, a mező a ventSSO-oldalra linkel
  (HUMAN-QUEUE).
- E-mail, jelszó, 2FA, munkamenetek, fióktörlés: soha nem a ventTaskban; link a ventSSO fiókoldalára.
- **Ha a ventSSO egy mezőt nem tud írni:** a mező csak olvasható + link; a hiány HUMAN-QUEUE-tétel és
  `ventsso` repó-issue tervezet; a csomag megáll és kérdez.
- Csak ventTask-beli (helyi, felhasználónkénti): téma, sűrűség, dátumformátum, a hét első napja,
  toast-idő, out of office, rövidítések, oldalsáv-állapot.

**Világos téma:** a tokenek a `venture-design` repóban kapnak `data-theme="light"` értékkészletet (PR
ott; WCAG AA mindkét témán); a ventTask téma-váltót kap, a `theme-color` meta követi. **Csak javaslat**,
amíg a tulajdonos nem hagyja jóvá: a család többi appjára is hat (állj meg).

**Oldalsáv és navigáció:**

| Kód | Szabály |
|---|---|
| N3 | kedvenc projektek (csillag, külön „Kedvencek” blokk), húzással rendezhető projektlista, felhasználónként |
| N4 | mappák a projektek fölött; workspace-szintűek, owner / admin kezeli; egy projekt egy mappában; összecsukható, felhasználónként megmarad; a privát projekt a mappában is csak a jogosultnak látszik |
| U6 | projekt-ikon vagy -emoji a színpötty helyett / mellett (beállítások, létrehozás) |
| U2 | „Legutóbb megnyitott” (task és projekt, 10 db, felhasználónként, workspace-en belül) a ⌘K üres állapotában és a Saját napom oldalsávjában; törölt vagy elérhetetlen elem nem jelenik meg (404-szabály) |
| U1 | billentyűparancs-lap `?`-re, öt nyelven; a rövidítések egy helyen (`useHotkeys`), a lap ebből generálódik |

### 23.2 M6.2 — Task-szint

- **Típusok (T2, T3):** `type` = `task` | `milestone` | `approval`; approval-nál `approval_status` =
  `pending` | `approved` | `changes_requested` | `rejected`. Milestone: rombusz ikon (lista, board,
  naptár), kipipálható, a Dashboardon / Workloadon külön. Approval: a felelősnél „Jóváhagyás / Változtatás
  kell / Elutasítás” gombsor; a döntés aktivitás-sor és Inbox-értesítés a kérőnek; elutasítás és
  változtatás után a task nyitott marad. „Convert to”: task ↔ milestone ↔ approval ↔ subtask
  (szülő-jelölttel); visszavonható. Az importer az Asana milestone- és approval-típusát megfelelteti
  (idempotens újrafuttatás frissít).
- **Dátumok (T4):** `start_on` (DATE, opcionális) a `due_on` mellé, `start_on ≤ due_on`. A naptárban sáv.
  A gyors felvétel az öt nyelvű tartományt értelmezi („márc 3–7”, „Mar 3-7”, „3.–7. März”).
- **Duplikálás (T1):** opciók: altaskok, leírás, felelős, dátumok, címkék, mezők, mellékletek-
  hivatkozás, követők; a létrehozó a szerző; a melléklet nem másolódik bájtra. **Follow-up:** új task
  ugyanabban a projektben, „Follow-up of: …” hivatkozással; felelőst és dátumot a felhasználó választ.
- **Emlékeztető (T8):** felhasználónként, UTC-ben tárolva, a felhasználó időzónájában megjelenítve,
  állapot: pending / kész / elvetett; ütemezett job → Inbox + böngésző-értesítés (23.7) + opcionálisan
  ventMail; a határidő előtti automatikus emlékeztető beállítás, nem kötelező.
- **Borítókép (T7):** kép-mellékletből a boardon; csak `clean` állapotú képből és csak a bélyegkép-
  variánsból (9. szabály); a „Kártya megjelenése” (23.3) kapcsolja.
- **Task-hivatkozás (T9):** a Tiptap allowlist új `taskRef` node-ot kap (id + workspace); `#` vagy `[[`
  után workspace-en belüli taskkereső (Meilisearch); élő chip címmel, állapottal, típus-ikonnal. Ha a
  néző nem láthatja: „Korlátozott task”, cím és létezés-szivárgás nélkül (1., 2. szabály). A szerveroldali
  allowlist (`RichText`) és a sanitizer is bővül.
- **Kontextusmenü (B9 vége):** *task-sor / kártya* (lista, board, naptár, Saját napom, találat):
  Megnyitás, Megnyitás új lapon, Link másolása; Kész / Nem kész, Altask hozzáadása; Duplikálás, Follow-up;
  Konvertálás →; Áthelyezés szekcióba →, Hozzáadás projekthez →; Felelős →, Határidő →, Prioritás →;
  Emlékeztető →; Törlés (UndoToken). *Szekció:* a „…” menü tartalma. *Projekt az oldalsávon:* Kedvenc,
  Átnevezés, Ikon / szín, Mappába helyezés, Beállítások, Archiválás, Link másolása. Több kijelölt tasknál
  a menü tömeges műveletként fut. Telefonon nincs jobb klikk: „…” menü és hosszú nyomás (ha nem húzás).
- **Navigáció (U3, U1):** minden task- és projektsor valódi `<a href>`; ⌘ / Ctrl + klikk és középső
  klikk új lapon, a sima klikk a panel. Shift + klikk tartományt, ⌘ / Ctrl + klikk egyenként jelöl; a
  tömeges sáv megjelenik.

### 23.3 M6.3 — Nézetek és projekt-szint

| Kód | Szabály |
|---|---|
| N1 | Board-swimlane: csoportosítás felelős, prioritás, egyszeres választású egyedi mező vagy címke szerint; a húzás sávok között az adott mezőt állítja (If-Match); összecsukható sávok; nézet-preferencia felhasználónként |
| N2 | Kártya megjelenése: felelős, határidő, prioritás, címkék, altask-számláló, melléklet-szám, borító, egyedi mezők (max. 4); projektenként admin-alapértelmezés, a felhasználó felülírhatja |
| N6 | Projekt-státusz: On track / At risk / Off track / On hold / Complete; státuszjelentés Tiptap-szöveggel (opcionális sablon: „Mi készült el / Mi következik / Kockázatok”); előzmények, értesítés a követőknek; státusz-pötty az oldalsávon és a projektlistán; heti emlékeztető a projekt-adminnak (kikapcsolható) |
| N8 | Workload: workspace- és projektszinten emberek × hetek rács; terhelés becsült idő (23.4) vagy taskszám szerint, átkapcsolható; kapacitás felhasználónként (óra / hét), az OOO levonva; túlterhelés-kiemelés, húzással átütemezés és átadás; csak a látható taskokból számol (2. szabály) |
| N9 | Dashboard fül projektenként és workspace-szinten (projekt-szűrővel): nyitott / kész / lejárt, állapot szerint, felelős szerint, elkészült az idő függvényében (burn-up), lejárt felelősönként, becsült vs. rögzített idő, milestone-ok; a grafikonok design-tokenekből színeződnek, mindkét témán AA; saját chunk, a csomagméret-őr alatt |

### 23.4 M6.4 — Idő

- **T5:** `estimate_minutes` a taskon; időbejegyzés (felhasználó, task, kezdet, vég, perc, megjegyzés).
  Stopper: felhasználónként egyszerre egy fut, a topbaron látszik, oldalváltáskor is megy; kézi
  rögzítés; összesítés a taskon és az altaskokon; CSV-export formula-védelemmel (mint az M5.6 S7); a
  saját bejegyzést a szerző szerkeszti és törli (UndoToken), a projekt-admin olvassa; az importer az
  Asana idő-mezőit (ha vannak) megfelelteti. Ez **felülírja** a 21. fejezet „időnyilvántartás” nem-célját
  (a rejtett megfigyelés — képernyőidő, aktivitás-pontszám — továbbra is **soha**).
- **U7 Fókuszmód:** csak a mai taskjaim, egy oszlopban, minden más elrejtve; Pomodoro (25/5, állítható),
  ami a futó stopperhez köti az időt; `prefers-reduced-motion` mellett mozgás nélkül; billentyű: `F`.

### 23.5 M6.5 — Sablonok (T6)

- **Projekt mentése sablonként.** Bekerül: szekciók, taskok (relatív dátumokkal a projekt kezdetéhez),
  altaskok, mezők, címkék, típusok, kártya-beállítás, opcionálisan a leírások. Nem kerül be: felelős,
  komment, melléklet, idő.
- **Task-sablon:** egy task az altaskjaival, a projekt „New task ▾” menüjéből.
- **Láthatóság:** workspace-szintű (owner / admin kezeli) és saját sablonok.
- **Alkalmazás:** egyetlen tranzakciós Action, idempotencia-kulccsal, visszavonható; az onboarding
  sablonja is ezen az úton jön. Workspace-ek között nem visz át adatot (a másolás M7).

### 23.6 M6.6 — Együttműködés

| Kód | Szabály |
|---|---|
| E1 | Projekt-üzenetek fül: bejegyzések Tiptap-pal, kommentekkel, reakciókkal, @említéssel, task-hivatkozással; értesítés a tagoknak / követőknek; kitűzés; szerkesztés és törlés a szerzőnek (UndoToken) |
| E2 | Projekt-doksik (wiki): oldalfa projektenként, két szint mély; Tiptap, task-beágyazással (élő chip vagy kártya); utolsó szerkesztő és időpont; verzióelőzmények (utolsó 50) visszaállítással; mentés If-Match-csel, ütközésnél 409 + összevetés-nézet (a valós idejű CRDT M7); a keresésben is megjelenik; a privát projekttel együtt privát |
| E3 | Űrlap → task: projektenként több nyilvános űrlap; mezők: cím, leírás, e-mail, egyedi mezők megfeleltetése, opcionális fájl (Files út, presigned, scan); a beküldés a választott szekcióba task, a beküldő e-mailje a taskon; nem kitalálható token, kikapcsolható, újragenerálható; rate limit + honeypot, harmadik féltől jövő captcha **nincs**; ventCookie az oldalon; öt nyelven, a böngésző nyelve szerint; a beküldőnek nincs hozzáférése a workspace-hez |
| E4 | Proofing: `clean` kép-mellékleten gombostű egy pontra → komment-szál; a pin opcionálisan altaskká alakítható; a pinek az aktivitásban és az Inboxban is megjelennek; PDF első oldal csak, ha a meglévő előnézet-lánc már adja |

Ez **felülírja** a 21. fejezet „űrlapok” és „dokumentumok / wiki” nem-célját. Nyers HTML sehol nem tárolódik
(Tiptap JSON allowlist).

### 23.7 M6.7 — Értesítések

- **E5 Web Push:** VAPID-kulcsok env-ben; feliratkozás eszközönként, a meglévő service worker
  kiegészítésével (adatos választ továbbra se cache-eljen); a push szövege **nem tartalmaz task-
  tartalmat**, csak „Új említés a(z) X projektben” típusú, nyelvesített sort és linket; „ne zavarj” idősáv
  és munkanapok; kijelentkezéskor leiratkozás. A mobil natív push M7.
- **I4 ventMail összefoglaló:** a `SendDigests` / `venttask_digest` bővül: napi vagy heti, a felhasználó
  választ; tartalom: ma esedékes, lejárt, nekem kiosztott, említések, a követett projektek
  státuszjelentései; OOO alatt kimarad; a sablon-változás HUMAN-QUEUE (H4 mintára). Slack nincs.

### 23.8 M6.8 — Integrációk

- **I1 Naptár-feed (ICS):** személyes, titkos tokenes URL (újragenerálható, visszavonható); csak a nekem
  kiosztott, általam látható taskok; opcionálisan kiválasztott projektek; alapból csak cím, dátum,
  projektnév és link, a leírás kikapcsolt opció; a token hash-elve tárolva.
- **I2 E-mailből task:** személyes címzés (`<token>@in.task.ventureco.app` vagy a ventMail inbound
  route-ja szerint); tárgy → cím, törzs → leírás (plain text → Tiptap), mellékletek → Files (scan);
  cc-ben szereplő tag → követő; csak a fiókhoz tartozó, ventSSO-ban ellenőrzött feladócímről. A ventMail
  inbound még nem él: `InboundMail` kontraktus + Null driver + aláírás-ellenőrzött webhook-végpont;
  HUMAN-QUEUE. Ez **felülírja** a 21. fejezet „e-mailből task” nem-célját.
- **G1 Google Drive** (workspace-szinten owner / admin kapcsolja): opcionális szűkítés engedélyezett
  Google Workspace domain(ek)re; kikapcsoláskor a hivatkozások sima linkként maradnak. Felhasználó-
  szinten a Google Picker a tag saját fiókjával nyílik, **csak `drive.file`** scope-pal; a jogosultság a
  Google-é. Csatolás: fájl vagy mappa **hivatkozásként** (drive id, típus, név, mimeType, ikon,
  webViewLink, ki csatolta); tartalmat nem másolunk és nem proxyzunk. A refresh token envelope-
  titkosítva (`VENTTASK_TOKEN_KEK`, az Asana-token mintájára), felhasználónként visszavonható, fióktörlésnél
  és ventSSO-tagság-megszűnésnél törlődik. `CloudDriveLinker` kontraktus (Null + Google driver,
  `GOOGLE_DRIVE_LIVE` flag). Ha `drive` / `drive.readonly` scope kellene: a csomag megáll.

### 23.9 M6.9 — Claude AI-asszisztens

Döntés: ADR-0016. Összefoglaló:
- Belépés: ⌘J, a topbar ✨ gombja, a ⌘K „Ask ventTask…” sora. Workspace-szinten owner / admin kapcsolja
  (alapból ki), havi kérés-kerettel.
- A `ClaudeAssistant` kontraktus + Null driver, `CLAUDE_LIVE` flag; szerveroldali hívás a közös Venture
  AI-rétegen át. A modell **csak strukturált tervet** ad tool use-zal: `create_project`,
  `create_section`, `create_task`, `update_task`, `move_task`, `assign`, `set_dates`, `add_subtasks`,
  `apply_template`; a szerver minden argumentumot sémára validál; szabad szöveges írás nincs.
- Kontextus: a felhasználó által látható projektek, szekciók és tagok neve és azonosítója; a mai dátum,
  időzóna, nyelv; konkrét task tartalma, ha a prompt hivatkozik rá és a felhasználó látja. **Soha**: más
  workspace adata, nem látható privát task, titok, e-mail-cím.
- Előnézet → alkalmazás: a terv checklist (létrehozás) vagy előtte → utána tábla (módosítás); semmi nem
  mentődik az „Alkalmaz”-ig; az alkalmazás egyetlen tranzakció a meglévő Actionökön át (policy, RLS,
  If-Match, audit); egy UndoToken a teljes tervre (60 s); taskonként egy aktivitás-sor „ventTask AI, X
  nevében”.
- Hibakezelés: ismeretlen ember / projekt: a sor jelöli, nem talál ki; legfeljebb 50 változás
  tervenként; bármely hibánál az egész terv visszagördül, hibatoasttal.
- Nyelv: a prompt az öt nyelv bármelyikén jöhet, a létrehozott szöveg a prompt nyelvén születik.
- Biztonság: prompt-injection védelem (a workspace tartalma adat, nem utasítás), rate limit
  felhasználónként és workspace-enként, log tartalom nélkül (azonosítók, tokenszám, tool-nevek). Az
  ÁSZF / DPA AI-kiegészítése HUMAN-QUEUE. Ez **felülírja** az F5 feltevést és a 21. fejezet „AI-funkciók”
  nem-célját — kizárólag ebben az asszisztensben, máshol AI-hívás nincs.

### 23.10 Közös szabályok (minden csomagra)

- Pozitív és negatív út, több workspace; a 404-szabály minden új route-on (bejáró-teszt bővítése);
  vendég, privát projekt, privát task.
- `RoleMatrixTest` bővül: mappa, sablon, űrlap, státusz, integrációk, approval-döntés, időbejegyzés.
- Öt nyelv: kulcsok, ICU-többesszám (RU), DE / RU képek csonkolás nélkül; időzóna-váltás
  (Europe/Budapest, UTC, America/Mexico_City) a dátum-, emlékeztető-, ICS- és digest-teszteken.
- Task-módosítás If-Match-csel (409 az aktuális állapottal); destruktív művelet UndoToken; optimista
  felület hibatoasttal.
- Új bérlői tábla `workspace_id` + RLS (`Schema::workspaceTable()`); `TenantIsolationTest` valódi
  PostgreSQL-en. Nyilvános végpontok (űrlap, ICS, e-mail-webhook): rate limit, tokenszivárgás-,
  enumeráció-teszt.
- a11y: a WCAG-audit minden új képernyőn, mindkét témán; a p95-budgetek (19. fejezet) nem romlanak, új
  oldal saját chunk.
- **Tilos:** natív `prompt` / `alert` / `confirm` és böngésző-kontextusmenü az app-felületen (szövegmező
  kivétel); profiladat igazságként a ventTaskban; jelszó / e-mail / 2FA kezelése; `@venture/*` szerkesztése;
  `*_LIVE` flag átbillentése; Google `drive` / `drive.readonly`; Drive-tartalom letöltése vagy proxyzása;
  nyers HTML doksikban, üzenetekben, űrlapokban; AI-hívás az M6.9-en kívül; a modell eredményének mentése
  előnézet és jóváhagyás nélkül; a v2 Vászon bármely részének megkezdése.

---

## Melléklet — dokumentumkészlet

| Dokumentum | Tartalom |
|---|---|
| `docs/venttask-specifikacio.md` | ez a dokumentum |
| `docs/venttask-uiux-terv.md` | képernyők, állapotok, toastok, mozgás, billentyűk; Figma node-térkép |
| Figma: „Venture Apps — Unified UI v2" → `26 · ventTask` | a látványterv |
| `docs/venttask-fejlesztesi-terv.md` | `CLAUDE.md`, repo-váz, fázisterv promptokkal és DoD-dal |
| `docs/api/openapi.yaml` | API-kontraktus (M0-ban indul) |
| `docs/adr/` | architekturális döntések |
