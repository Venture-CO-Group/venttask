# ventTask — UI/UX terv

**Verzió:** 1.0 · **Dátum:** 2026-11-25 · **Owner:** Tamás
**Figma:** „Venture Apps — Unified UI v2" → **`26 · ventTask`** oldal
<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=103-413>
**Kapcsolódó:** `venttask-specifikacio.md` · `venttask-fejlesztesi-terv.md`

> **Vizuális kérdésben a Figma dönt.** Ez a dokumentum azt rögzíti, amit a Figma nem mond ki:
> viselkedés, állapotok, szabályok, billentyűk, akadálymentesség — és a Figma node-térképét, hogy
> a fejlesztés közben minden képernyő megtalálható legyen. A felület címkéi a Figmában angolul
> vannak (forrásnyelv), a lokalizált képernyők a `10 · Localization` sorban.
>
> **Lefedettség:** 73 képernyő/állapot, 12 sorban. Minden, a specifikációban szereplő funkciónak
> van képernyője, a nyilvános marketing-landinggel együtt. Ami szándékosan nincs: a v1.1-es
> funkciók (az M7-ben megépült Timeline, Táblázat, automatizációk képernyői: 11.10). Az M6 (v1.1) képernyői a 13–19. sorban
> vannak, viselkedésük a 11. fejezetben (node-térkép: `docs/design/README.md` „M6”).

---

## 1. Tervezési elvek

1. **A nap a főszereplő.** A kezdőlap a Saját napom; a lendületvonal minden pillanatban megmondja,
   hol tartasz.
2. **Egy mozdulat, nem egy űrlap.** Felvétel: cím + Enter. Minden más mező chipként, utólag.
3. **Visszavonás megerősítés helyett.** Törlés, áthelyezés, tömeges művelet → toast, 8 mp Undo.
4. **A workspace mindig látszik.** Átívelő nézetben minden sor workspace-címkét kap; a váltó egy
   kattintás vagy `G` majd `W` (H16: a `⌘⇧W`-t a böngészők lefoglalják).
5. **Egy család, egy nyelv.** Unified UI v2 shell, tokenek, komponensek. App-szín: **napsárga
   `#FFE14D`** (`app/task`). Csak sötét téma.
6. **Öt nyelv, nulla csonkolás.** Minden komponens bírja a német és az orosz hosszt.

---

## 2. Ami a Figmába került a meglévő UI-fájlban

| Hol | Mi | Node |
|---|---|---|
| `Venture · Color` változók | **`app/task` = `#FFE14D`** | `VariableID:103:406` |
| `02 · Components` → `AppIcon` | új variáns: **`app=task`** (pipa ikon) | `103:407` |
| `02 · Components` → `GlowLine` | új variáns: **`app=task`** | `103:412` |
| `02 · Components` | új komponenskészlet: **`Toast`** (`tone` = success / info / warning / danger / progress; `Title`, `Description`, `Action`, `Show action`, `Show description`) — a család többi appja is használhatja | `104:490` |
| `26 · ventTask` → `ventTask · Components` | **`TaskRow`** (listasor) és **`TaskCard`** (board-kártya) | `106:195`, `106:232` |

Minden szín, térköz, lekerekítés és betűstílus a fájl meglévő változóihoz és stílusaihoz kötött;
nyers hex és px érték nincs a képernyőkön (kivétel: a lendületvonal fénye, ami a `GlowLine`
mintáját követi).

**A `venture-ui`-ba visszaépítendő (külön PR a megosztott repóban, M0.5):** `VtToast` +
`useToast()` · `VtDrawer` · `VtPopover` / `VtMenu` · `VtDatePicker` · `VtAvatarStack` ·
`VtSegmented` · `VtKbd` · `VtStepper` · `VtSkeleton` · `VtCommandPalette`. App-szintű komponens
marad: `TaskRow`, `TaskCard`, `MomentumLine`, `QuickAdd`, `WorkspaceSwitcher`.

---

## 3. Figma node-térkép

### 01 · Core
| Képernyő | Node | Megjegyzés |
|---|---|---|
| My Day | `112:736` | gyors felvétel gépelés közben, értelmezett chipekkel |
| Workspace switcher | `112:1176` | 4 tagság, függő meghívó, létrehozás / csatlakozás / kilépés |
| My Day · Empty | `112:1686` | üres állapot + billentyű-tippek |
| Quick add (Q) | `112:1916` | modális felvétel, mezőchipek, „Create more" |
| Command palette (⌘K) | `112:2417` | „This workspace / All workspaces" kapcsoló |
| Inbox | `112:2959` | átívelő, előnézeti panellel |

### 02 · Project views
| Képernyő | Node |
|---|---|
| Project · List | `113:1488` |
| List · Filter & bulk select | `113:2009` |
| Project · Board | `113:2662` |
| Board · Dragging & column menu (WIP, drop slot) | `113:3350` |
| Calendar · Month | `113:4120` |
| Calendar · Week & unscheduled | `113:4567` |

### 03 · Task
| Képernyő | Node |
|---|---|
| Task detail (drawer) | `114:3248` |
| Task detail · Comments, activity & mention | `114:4199` |
| Task pickers & menus (felelős, dátum, ismétlődés, prioritás, címke, projekt, függőség, ⋯ menü, egyedi mező, rendezés) | `114:5098` |
| Attachments & upload states | `115:4229` |
| New project (sablonok) | `115:4372` |
| Project · Empty (tanító taskok) | `115:5199` |

### 04 · Project settings, archive, trash, labels
| Képernyő | Node |
|---|---|
| Project settings · General | `115:5565` |
| Project settings · Members | `115:5864` |
| Project settings · Fields & sections | `115:6271` |
| Project · Archived (read-only) | `116:5388` |
| Settings · Trash | `116:5931` |
| Settings · Labels | `116:6362` |

### 05 · Workspace
| Képernyő | Node |
|---|---|
| Settings · Members (+ tag-menü) | `116:6744` |
| Settings · Invite people | `116:7267` |
| Settings · Invitations & invite link | `116:7630` |
| Settings · Roles & permissions | `116:8058` |
| Settings · Remove member | `116:8457` |
| Settings · Workspace general | `116:8766` |

### 06 · Billing és személyes beállítások
| Képernyő | Node |
|---|---|
| Plan & billing | `117:6997` |
| Compare plans | `117:7367` |
| Limits & downgrade (+ ülés-limit) | `117:7887` |
| Profile & language | `117:8360` |
| Notifications | `117:8741` |
| Keyboard shortcuts | `117:9139` |

### 07 · Asana import és export
A monday.com-import (M8.1) ugyanezeket a képernyőket használja; a token-kártyának és a board-listának saját képernyői a
„07b · M8.1” sorban vannak. Kapcsolódás után a token nem látszik, csak a fiók neve; board nincs előre kijelölve.

| Képernyő | Node |
|---|---|
| Import · 1 Source | `118:7908` |
| Import · 1 Source · monday.com: token | `287:28735` |
| Import · 1 Source · monday.com: boardok kiválasztása | `287:29113` |
| Import · 1 Source · monday.com: elutasított token | `287:29505` |
| Import · 2 Detect & preview | `118:8270` |
| Import · 3 Map people & fields | `118:8610` |
| Import · 4 Options | `118:9026` |
| Import · 5 Running | `118:9344` |
| Import · 6 Report (+ undo) | `118:9633` |
| Settings · Import & export (előzmények, export) | `118:9968` |

### 08 · Onboarding és vendég
| Képernyő | Node |
|---|---|
| Sign in with ventSSO (+ átirányítás, hiba) | `119:8795` |
| Accept invitation (+ lejárt meghívó) | `119:8841` |
| 1 Create workspace | `119:8896` |
| 2 Where are you coming from | `119:8971` |
| 3 First project | `119:9044` |
| 4 Invite your team | `119:9133` |
| M8.0 sor címke — meghívott útja (2026-12-04) | `184:28738` |
| Invite · kijelentkezve · meghívó (meghívó, workspace, maszkolt cím) | `184:28739` |
| Invite · kijelentkezve · meghívó-link (csak workspace) | `184:28787` |
| Invite · a link nem használható (semleges) | `184:28834` |
| Auth · sikertelen bejelentkezés („Try again”) | `184:28882` |
| Invite · Accept · erősítsd meg a címed | `184:28932` |
| Invite · Accept · másik fiók („Sign in with another account”) | `184:28979` |
| Invite · Join · más e-mail-domain | `184:29023` |
| Mobil · Invite · kijelentkezve · meghívó (390) | `184:29067` |
| Guest view (restricted) | `119:9235` |

### 09 · System
| Képernyő | Node |
|---|---|
| Toasts | `120:9280` |
| Motion (élő keyframe-demókkal) | `120:9547` |
| State · Offline & sync | `121:9510` |
| State · Session expired & new version | `121:9984` |
| State · Error & access pages (6 állapot) | `121:10462` |
| State · Loading skeleton | `121:10592` |

### 10 · Localization
| Képernyő | Node |
|---|---|
| HU · My Day | `121:10808` |
| DE · My Day | `121:11227` |
| RU · My Day | `121:11646` |
| ES · My Day | `121:12065` |
| Language menu | `121:12484` |

### 11 · Mobile és e-mail
| Képernyő | Node |
|---|---|
| Mobile · My Day | `122:11405` |
| Mobile · Projects & workspace switcher | `122:11519` |
| Mobile · Board | `122:11659` |
| Mobile · Task detail | `122:11897` |
| Mobile · Quick add sheet | `122:11990` |
| Mobile · Inbox | `122:12114` |
| Email · Workspace invitation | `122:12242` |
| Email · Daily digest | `122:12267` |
| Email · Mention / assignment | `122:12317` |

### 12 · Marketing landing
| Képernyő | Node |
|---|---|
| Landing · Desktop (1440, teljes oldal) | `124:12012` |
| Landing · Mobile (390) | `125:12347` |
| Landing · Nav states (belépési övezet állapotai) | `125:12493` |

### 13–19 · M6 (v1.1)
Csomagonként a 11. fejezetben (M6.0: 11.0 … M6.9: 11.8); a teljes táblázat a `docs/design/README.md` „M6” szakaszában.

### 21 · M7
Sorkeret: `167:26609`. A keretek a meglévő komponensekből készültek; a teljes táblázat a `docs/design/README.md` „M7 (21. sor)” szakaszában, csomagonként a 11.10-ben.

| Képernyő | Node |
|---|---|
| Több felelős (M7.2a) | `182:28544` |
| Doksi-bővítések: sablon, kép, melléklet (M7.2) | `167:26654` (+ `157:26454`, `157:26298`) |
| Mentett nézetek (M7.3) | `167:26610` |
| Táblázat (M7.4) | `167:26614` |
| Timeline (M7.5) | `167:26618` |
| API-kulcsok (M7.6) | `167:26622` |
| Webhookok (M7.7) | `167:26626` |
| Automatizációk (M7.8) | `167:26630` |
| Nyilvános board-link (M7.9) | `167:26634` |
| Közös leírás-szerkesztés (M7.10–11) | `167:26638` |
| AI: altask-bontás és összefoglaló (M7.12) | `167:26642` |
| Másolás másik workspace-be (M7.13) | `167:26646` |
| Claude-projekt link (M7.14) | `167:26650` |

A KEK-rotációhoz (M7.1) és a CRDT-infrához (M7.10) nincs felület.

---

## 4. Felületi váz

- **Asztali (≥ 1024 px):** 248 px oldalsáv + topbar (60 px) + tartalom (`padding 32/40/56/40`,
  `gap 20`). A tartalom tetején a `GlowLine app=task`.
- **Oldalsáv sorrend:** app-fej → **workspace-váltó** → My Day (számláló: ma hátralévő) · Inbox
  (olvasatlan) · Search → PROJECTS (kedvencek elöl, húzással rendezhető, `+`) → WORKSPACE (Members ·
  Import · Settings) → felhasználó („4 workspaces").
- **Vendég:** csak a megosztott projektek; nincs Members / Import / Settings; borostyán
  „You are a guest" kártya; a tiltott gombok nem halványak, hanem **nincsenek** (a Figmában a
  halvány állapot csak a különbséget jelzi).
- **Tablet (768–1023 px):** az oldalsáv ikonsávvá csukódik (64 px); a címkék képernyőolvasónak megmaradnak (H17: hoverre nem nyílik ki).
- **Mobil (< 768 px):** alsó fülsáv (My Day · Projects · **+** · Inbox · Me); a task-részlet teljes
  képernyő; a Board oszlopai vízszintesen, snap-görgetéssel; a workspace-váltó alsó lap.
- **URL:** `/w/{workspace}/…`; a task-panel a nézet URL-jéhez fűzve (`?task={id}`), így a Vissza
  gomb bezárja.

---

## 5. Képernyőnkénti viselkedés

### 5.1 Saját napom
- A fejléc szűrője: *All workspaces* (alap) / egy workspace. Egy tagságnál a szűrő és a
  workspace-címkék nem jelennek meg.
- Sorrend a blokkon belül húzható; a blokkok között húzva a `my_day_date` változik, a határidő nem.
- Kipipálás: a sor 320 ms múlva a blokk aljára, a „kész" csoportba csúszik (nem tűnik el — a nap
  végéig látszik, amit elvégeztél).
- A „Next 7 days" és a „Later" alapból csukva; az állapot megjegyződik.

### 5.2 Gyors felvétel
- `Q` bárhol megnyitja (kivéve szövegmezőben). A Saját napomon a beágyazott mező kap fókuszt.
- Az értelmezett token **gépelés közben** chippé alakul; `Backspace` a chip előtt visszaalakítja
  szöveggé. A chip kattintásra a megfelelő választót nyitja.
- `Enter` hozzáad és a mezőben marad; `⌘Enter` hozzáad és megnyitja a taskot; `Esc` bezár, a
  piszkozat megmarad a munkamenet végéig.
- Workspace: az aktív; a modálban váltható. Projekt nélkül a privát listára kerül.

### 5.3 Lista
- Sor hover: `surface/hover`; a pipa helyén húzófogantyú jelenik meg a sor elején.
- Cellára kattintva a megfelelő választó nyílik (nem a panel); a címre kattintva a panel.
- Kijelölés: `⌘`/`Ctrl`+kattintás, `Shift`+kattintás tartomány; a tömeges sáv alul középen úszik.
- Oszlopfej húzással átméretezhető; a `⋯` oszlopmenüben ki-be kapcsolható.
- A „Done" szekció alapból csukva.

### 5.4 Board
- Húzás: a kártya felemelkedik (1,02 skála, −3°, `Elevation/Popover`), az eredeti helye 35%-ra
  halványul, a céloszlop kerete `accent/line`, a beszúrás helyén szaggatott rés nyílik.
- „Kész-oszlopba" ejtve a task kész lesz; kihúzva újranyílik. Mindkettő visszavonható toastból.
- WIP-limit túllépve: a darabszám-badge borostyán, tooltip mondja meg a limitet. Nem tilt.
- Oszlop húzása a fejlécnél fogva; `Add section` a sor végén.
- 5+ oszlopnál vízszintes görgetés; a nézet megjegyzi a görgetési pozíciót.

### 5.5 Naptár
- Havi: napra kattintva beágyazott gyors felvétel; 3-nál több elem „+N more" → nap-popover.
- Kész task halványan, pipával. Hétvége sötétebb háttér; a mai nap `accent/soft` + kitöltött szám.
- Heti: napi oszlopok, az „Unscheduled" fiók jobbról; onnan húzva határidőt kap.

### 5.6 Task-panel
- 620 px, jobbról; a mögötte lévő nézet 45%-os fátyol alatt látszik és **görgethető marad**.
- Mentés mezőnként, azonnal; nincs Mentés gomb. Hiba esetén a mező visszaugrik + hibatoast.
- Jelenlét a fejlécben („Anna is viewing"); a leírás szerkesztése közben a többieknél információs
  sáv („Anna is editing the description") — a többi mező közben szerkeszthető.
- A komment-mező a panel alján rögzített; `@` embereket, `#` taskokat ajánl; `⌘Enter` küld.
- Törölt komment helye megmarad; importált komment „Imported from Asana" címkét kap, az eredeti
  szerző nevével és dátumával.

### 5.7 Fájlok
- A teljes panel ejtőzóna; beillesztés vágólapról működik.
- Állapotok: Uploading (százalék, megszakítható) → Scanning → **Clean** (előnézet) | **Infected**
  (karantén, nem tölthető le) | **Not scanned** (csak letöltés, figyelmeztetéssel) | Too large.
- 90% tárhelynél figyelmeztető sáv; 100%-nál az új feltöltés áll le, semmi nem törlődik.

### 5.8 Tagok, meghívás, szerepek
- A szerep a sorban közvetlenül váltható (a tulajdonosé nem); a változás toastot ad Undo-val.
- Meghívó: több cím beilleszthető; hibás cím piros chip, a többi ettől még elküldhető. A modál
  megmondja az ülés-hatást, **mielőtt** elküldöd. Nyelv: automatikus / választható.
- Tag eltávolítása: megerősítő dialógus (visszafordíthatatlan a hozzáférés szempontjából), a nyitott
  taskok sorsának kötelező megadásával.
- A szerep-mátrix v1-ben csak olvasható; két kapcsoló állítható (tag hívhat-e, privát projekt).

### 5.9 Számlázás
- A csomag, az ülések és a számlák a ventPay-ből jönnek; a fizetési mód kezelése a ventPay
  portálján nyílik. Az ülésszám helyben állítható (arányosított díj kiírva).
- Lefelé váltás: kötelező választó, mely projektek maradnak aktívak. **Soha nem törlünk.**
- Ülés-limit meghíváskor: a meghívó elmentődik, beágyazott ajánlat ad +1 ülést.

### 5.10 Import
- A varázsló bármelyik lépésnél elhagyható; a piszkozat megmarad.
- Futás közben a lap bezárható; a folyamat „progress" toastban és az Inboxban él tovább.
- A jelentés első sora mindig a **darabszám-egyezés** a forrással. Visszavonás 7 napig.

### 5.11 Onboarding
- Négy lépés, mindegyik kihagyható a 2.-tól. A nyelv a jobb felső sarokban már itt váltható.
- Meghívottként a „Create workspace" kimarad: az „Accept invitation" után rögtön a workspace nyílik.

### 5.12 Marketing landing és a belépési övezet

A landing a nyilvános nyitóoldal; a felépítése: nav → hero → termék-előnézet → bizalmi sáv →
funkciók → Asana-költözés → nyelvek → árak → Venture-család → záró CTA → lábléc.

**Belépési övezet — három helyen, mindig ugyanazzal a két művelettel:**

| Hol | Mit tartalmaz |
|---|---|
| **Nav (ragadós)** | keretezett blokk a jobb szélen: „Have an account?" + **Sign in** + **Start free**. A Sign in soha nem kerül menü mögé, mobilon sem |
| **Hero jobb oldala** | kiemelt „Welcome back" kártya (`accent/line` keret, fény): **Sign in with ventSSO** · **Create a free workspace** · meghívó-link beillesztése |
| **Záró CTA** és mobilon a **ragadós alsó sáv** | Sign in + Start free |

Állapotok (`125:12493`): kijelentkezve (alap) · **már bejelentkezve ventSSO-val** → a blokk a nevet
és egy „Open ventTask" gombot mutat, ami az utoljára használt workspace-be visz · **meghívó-linkkel
érkezve** → a „Start free" helyén a meghívás elfogadása · görgetve → üveg-hátterű ragadós nav.

Szabályok: a „Sign in" a ventSSO-ra irányít, visszatérés után az utolsó workspace nyílik; a
„Start free" ugyanoda, majd az onboarding 1. lépésére. A nyelvváltó a navban van, a választás a
belépés után a fiók nyelve lesz. A süti-sáv a ventCookie-é (bal alsó sarok, nem takarja a belépési
övezetet); az analitika csak hozzájárulás után tölt be. A landing mind az öt nyelven elkészül; az
árak a ventPay-ből jönnek, nem kézzel írt számok.

---

## 6. Toast-rendszer (Figma: `120:9280`)

| Típus | Időtartam | Művelet | Példa |
|---|---|---|---|
| Siker + Undo | 8 s, visszaszámláló csík, hover megállítja | Undo (`⌘Z` is) | „Task deleted" |
| Siker | 4 s | – | „Invite sent to 2 people" |
| Információ | 6 s vagy a műveletig | opcionális | „Anna changed the due date" |
| Figyelmeztetés | 8 s | kötelező | „Storage is 92% full" |
| Hiba | nem tűnik el | Retry | „Could not save …" |
| Folyamat | amíg tart; utána sikerré alakul | Cancel / View | feltöltés, import, export |

- **Hely:** jobb alsó sarok, 24 px margó; legfeljebb 3 látszik, a régebbiek 96% / 92% méretben és
  halványabban mögöttük, fölöttük „+N more". Mobilon teljes szélesség a fülsáv fölött, lefelé
  húzva elvethető.
- **Összevonás:** azonos típusú művelet 2 másodpercen belül egy toast („3 tasks moved"), egy Undo
  mindet visszavonja.
- **Szöveg:** cím 1 sor, leírás legfeljebb 2 sor, a művelet-felirat nem törik. A hiba megmondja, mi
  történt és mi a teendő — „Something went wrong" önmagában tilos.
- **Akadálymentesség:** `role="status"` (hiba: `role="alert"`), a fókuszt nem veszi el; `Esc` a
  legújabbat veti el; a művelet `Tab`-bal elérhető; a visszaszámláló csík dekoratív
  (`aria-hidden`).
- **Megerősítő dialógus csak:** workspace törlése, lomtár ürítése, import elvetése, tag eltávolítása.

---

## 7. Mozgás (Figma: `120:9547`)

| Token | Érték | Görbe | Hol |
|---|---|---|---|
| `motion/instant` | 80 ms | linear | hover, lenyomás |
| `motion/fast` | 140 ms | ease-out | popover, tooltip, toast ki |
| `motion/base` | 200 ms | `cubic-bezier(.2,.8,.2,1)` | toast be, pipa, fülek |
| `motion/slow` | 320 ms | `cubic-bezier(.4,0,.2,1)` | panel, modál, sor összecsukása |
| `motion/spring` | ~380 ms | stiffness 420 · damping 32 | ejtés, átrendezés |
| `motion/pulse` | 600 ms | ease-out | lendületvonal |

A tokenek a `@venture/design`-ba kerülnek (`--vt-motion-*`), nem az appba. A Figma Motion lapján
hat **lejátszható** demó van (toast be/ki, kipipálás, lendület-impulzus, kártya felemelése, panel
becsúszása, skeleton); a lap alján a teljes interakció-táblázat 16 sorral, mindegyikhez a
`prefers-reduced-motion` megfelelővel.

Szabályok: csak `transform` és `opacity` animálódik (kivétel: a lendületvonal szélessége és a
board-rés magassága, mindkettő `will-change` nélkül, rövid elemen); egyszerre legfeljebb egy
figyelemfelkeltő mozgás; a skeleton csak 300 ms várakozás után jelenik meg és legalább 400 ms-ig
marad; mások valós idejű változása 600 ms `accent/soft` felvillanással jelez.

---

## 8. Többnyelvűség a felületen

- A nyelvválasztó a topbar nyelvjelzőjén és a Profile & language képernyőn; öt kártya, mindegyik a
  saját nyelvén írva (`Magyar`, `English`, `Deutsch`, `Русский`, `Español`).
- **Hossz-terhelés** a DE és RU képernyőkön ellenőrizve: a gombok szélessége a tartalomhoz nő, az
  oszlopfejek és a workspace-alcím egy sorra csonkolnak **tooltippel**, a toast leírása két sorra
  törhet. Rögzített szélességű szövegdoboz csak az avatarban és a billentyű-jelzőben van.
- **Cirill:** az Inter és a JetBrains Mono rendben; a Space Grotesk a Figmában megjelenítette a
  cirill címsort, de a webfont tényleges jelkészletét az M0.5 ellenőrzi — ha hiányos, `:lang(ru)`
  alatt a címsor Interre vált (`@venture/design`).
- A felhasználói tartalom (task- és projektnevek) nem fordítódik — a lokalizált képernyők ezt
  szándékosan mutatják.
- Idézőjelek, dátum- és számformátum nyelvenként (`„ "`, `« »`, `2026. 11. 25.`, `25. Nov.`,
  `25 нояб.`).

---

## 9. Billentyűk és akadálymentesség

A teljes lista a `117:9139` képernyőn. Kiegészítő szabályok:

- Egybetűs gyorsbillentyű csak akkor él, ha nincs fókusz szövegmezőben; a beállításokban
  kikapcsolható.
- A húzás billentyűs megfelelője: `⌘↑/↓` (sorrend), `⌘←/→` (szekció). A képernyőolvasó bemondja az
  új helyet („Moved to Review, position 1 of 3").
- Fókuszgyűrű: 2 px `accent/default`, 2 px eltartással, minden interaktív elemen.
- Kontraszt: minden szöveg ≥ 4,5:1. A címke- és workspace-pillek 14%-os háttéren a saját színükkel
  írnak — az app-színek mind teljesítik `surface/1`-en; a `text/tertiary` csak nem lényegi
  metaadatra használható.
- A szín soha nem egyedüli jelzés: a prioritás zászló + szöveg, a lejárt határidő piros + „Overdue"
  csoport, a fájlállapot badge-szöveg.
- Modál és panel fókuszcsapdával, bezáráskor a fókusz a kiváltó elemre tér vissza.

---

## 10. Üres, betöltő és hibaállapotok

| Állapot | Hol | Figma |
|---|---|---|
| Üres nap | Saját napom | `112:1686` |
| Üres projekt (tanító taskokkal) | Board | `115:5199` |
| Betöltés | minden lista | `121:10592` |
| Offline, sorban álló műveletek, ütközés | globális | `121:9510` |
| Lejárt munkamenet, új verzió | globális | `121:9984` |
| 404 · privát projekt · törölt task · 500 · ventSSO nem elérhető · csak olvasható workspace | teljes oldal | `121:10462` |
| Archivált projekt | projekt | `116:5388` |
| Lejárt / visszavont meghívó | onboarding | `119:8841`, kijelentkezve `184:28834` |
| Csomaglimit, ülés-limit, tárhely | számlázás, meghívó, fájlok | `117:7887`, `115:4229` |

Más workspace erőforrása a felületen is **„nem található"** — soha nem „nincs jogosultság".

---

## 11. v1.1 (M6) képernyők és viselkedés

> A tulajdonos döntése (2026-11-29); a scope: spec 23. fejezet. A képernyők a Figma `26 · ventTask`
> oldalának 13–19. sorában vannak (teljes node-térkép: `docs/design/README.md` „M6”; csomagonként lent).
> **Minden frame alatt „Dev notes” blokk áll: számozott tűk a képernyőn és a hozzájuk tartozó
> viselkedési előírás. Ezek kötelező elfogadási kritériumok**, ugyanúgy, mint ez a dokumentum.
> Ha egy képernyő vagy állapot hiányzik: a csomag megáll, HUMAN-QUEUE-tétel („Figma hiányzik: …”);
> saját UI-t nem találunk ki. A „Light (proposal)” mód csak javaslat (11.1).
> **Állapot: megépült és élesítve** (M6.0–M6.13). Az M7 képernyői: 11.10.

### 11.0 M6.0 — Hibajavítások

| Képernyő | Node | Viselkedés |
|---|---|---|
| Avatar-menü és nyelv (B13) | `129:12433` | avatar-gomb a topbar keresője mellett (a menü: 11.1) |
| Jobb klikkes kontextusmenü (B9) | `129:12777` | közös `ContextMenu` a `VtMenu` stílusával, almenükkel; Shift+F10 és a menü billentyű; szövegmezőben és szerkesztőben a natív menü |
| Összecsukott oldalsáv, működő nav, logó-link (B7 B11 B12) | `131:13165` | gomb az oldalsáv-fejlécben és `[`: 64 px-es rail, 24 px ikonok, tooltip-címke; a workspace-váltó és a projektlista (színes pötty / ikon, tooltip) használható; megmarad felhasználónként és eszközönként; tableten az alapértelmezés marad; a logó + név a Saját napomra visz; a Members / Import / Settings valódi link `aria-current`-tel |
| Workspace-váltó a tartalom fölött (B8) | `131:13400` | teleportált popover `--vt-z-overlay`-en, minden eleme kattintható |
| New task → panel (B5) | `131:13615` | az aktuális nézet első csoportjába, a panel azonnal nyílik, a cím fókuszban és kijelölve; Lista, Board, Naptár |
| Task-panel mezőrács, redline (B6) | `132:14260` | kétoszlopos rács, fix ikon + címke oszlop (rés `--vt-space-2`), egyforma értékoszlop-kezdet; hosszú DE / RU címke tör |
| Szekció- és Sort-menü tipográfia (B2) | `132:14616` | minden teleportált felület a body betűtípusát és tokenjeit kapja |
| Említéslista és link-popover (B3 B4) | `134:15151` | az említéslista a menüstílust; a link-popover a kijelölés fölött: URL, „Alkalmaz”, „Link eltávolítása”, Esc; `http(s)` / `mailto`; ⌘K |
| Melléklet-állapotok (B10) | `134:15581` | ki van kapcsolva / hiányos konfiguráció érthető állapota; feltöltési hiba hibatoast |
| Favicon és app-ikonok (B1) | `134:15766` | minden nyilvános és app-oldalon |

### 11.1 M6.1 — Shell, fiók, személyes beállítások

- **Avatar-menü** (`129:12433`): fejléc (név, e-mail, OOO-jelző), Set out of office, Profil és
  beállítások, Nyelv (almenü, öt nyelv, azonnali váltás újratöltés nélkül), Téma, Billentyűparancsok,
  Fiók a ventSSO-ban (külső), Kijelentkezés. A bal alsó felhasználói sáv ugyanezt nyitja.
- **Beállítás-modál** (bal oldali fülek; mobilon teljes képernyős lap): Profil `135:15751` ·
  Megjelenés `135:16061` · Out of office `135:16380` · Értesítések `136:16693` · Integrációk
  `136:17085` · Billentyűparancsok (`137:17730`) · Adataim. A ventSSO-ba író mezők optimista felülettel
  mentődnek (siker: tükör frissül; hiba: visszaugrás + hibatoast); ahol a ventSSO nem ír, a mező csak
  olvasható + link. E-mail, jelszó, 2FA, munkamenet, fióktörlés: link a ventSSO-ra, visszatérő URL-lel.
- **Out of office:** az avatar jelzést kap; felelős-választó és @említés figyelmeztet („X szabadságon
  van …-ig, helyettes: Y”).
- **Oldalsáv** (`136:17418`): „Kedvencek” blokk (csillag), húzással rendezhető projektlista, mappák
  (összecsukhatók, megmaradnak), projekt-ikon / emoji a pötty helyett vagy mellett, projektmenü.
- **Billentyűparancs-lap** (`137:17730`): `?`-re, öt nyelven, a `useHotkeys` regiszterből generálva
  (ugyanaz a lista a beállítás-fülön).
- **⌘K · Legutóbb megnyitott** (`137:18054`): üres állapotban 10 elem; a Saját napom oldalsávjában is.
- **Világos téma (javaslat)** (`137:18261`): a Figma `Venture · Color` „Light (proposal)” módja. A ventTask
  téma-váltója (sötét / világos / rendszer) és a `theme-color` meta a `venture-design`-ba jóváhagyott
  értékkészletet követi. **Nyitott kérdés:** hogyan viselkedik a váltó a jóváhagyás előtt (a spec nem
  mondja ki) — a tulajdonos dönt.
- Szabályok: a toast-időtartam beállítható, a visszavonható toast legalább 8 s; a „mozgás csökkentése”
  kikapcsolja a 7. fejezet animációit (a `prefers-reduced-motion`-nel azonos hatás).

### 11.2 M6.2 — Task-szint

| Képernyő | Node | Viselkedés |
|---|---|---|
| Task-típusok és dátumtartomány a listában | `138:18615` | milestone: rombusz ikon; dátum-tartomány a sorban; approval-jelvény |
| Approval-döntés a panelen | `138:18792` | a felelősnél gombsor: Jóváhagyás / Változtatás kell / Elutasítás; döntés után aktivitás-sor |
| Dátumtartomány- és emlékeztető-választó | `138:19620` | `start_on ≤ due_on`; emlékeztető időpontja a felhasználó időzónájában |
| Duplikálás és follow-up | `139:19635` | opciós párbeszéd (altaskok, leírás, felelős, dátumok, címkék, mezők, melléklet-hivatkozás, követők); follow-up: felelős és dátum választható |
| Borítókép és kártya-megjelenés | `139:19947` | borító csak `clean` képből, bélyegkép-variáns; „Kártya megjelenése” kapcsolók (max. 4 egyedi mező) |
| Task-hivatkozás (#) | `139:20343` | `#` / `[[` után kereső; élő chip címmel, állapottal, típus-ikonnal; „Korlátozott task” a nem látható helyett |

- **Kontextusmenü:** task-sor / kártya, szekció, projekt az oldalsávon (a tartalom a spec 23.2-ben); a
  menü a `129:12777` váza; több kijelölt tasknál tömeges műveletként fut; telefonon a „…” menüből és
  hosszú nyomásra.
- **Navigáció:** a task- és projektsorok valódi `<a href>` (⌘ / Ctrl + klikk, középső klikk: új lap; sima
  klikk: panel); Shift + klikk tartományt, ⌘ / Ctrl + klikk egyenként jelöl, a tömeges sáv megjelenik.
- A „Convert to” és a törlés visszavonható toastot ad (8 s felületi, 60 s szerveroldali érvényesség).

### 11.3 M6.3 — Nézetek és projekt-szint

| Képernyő | Node | Viselkedés |
|---|---|---|
| Swimlane-ek | `140:20912` | sávok felelős / prioritás / egyszeres választású mező / címke szerint; összecsukhatók; húzás sávok között a mezőt állítja (If-Match) |
| Projekt-státusz és státuszjelentés | `140:21393` | öt státusz, jelentés Tiptap-szöveggel (opcionális sablon), előzmények; státusz-pötty az oldalsávon és a projektlistán |
| Workload | `141:21436` | emberek × hetek; terhelés becsült idő / taskszám; kapacitás, OOO levonva; túlterhelés-kiemelés; húzás = átütemezés / átadás |
| Dashboard | `141:21924` | kártyák (nyitott / kész / lejárt, állapot, felelős, burn-up, lejárt felelősönként, becsült vs. rögzített, milestone-ok); projekt- és workspace-szint; token-színek, mindkét témán AA |
| Kártya-megjelenés | `139:19947` | projektenként admin-alapértelmezés, felhasználói felülírás |

Állapotok: üres Dashboard / Workload (nincs adat) a meglévő üres-állapot mintával; a grafikon mellett
mindig szöveges / táblázatos megfelelő (a szín nem az egyetlen jelzés, 9. fejezet).

### 11.4 M6.4 — Idő

| Képernyő | Node | Viselkedés |
|---|---|---|
| Becslés és időmérés, futó stopper | `142:21718` | becslés a panelen; stopper a topbaron, oldalváltáskor is megy; kézi rögzítés; összesítés az altaskokkal |
| Fókuszmód + Pomodoro | `142:22586` | csak a mai taskjaim egy oszlopban; Pomodoro 25/5 (állítható), a futó stopperhez köti az időt; `F` billentyű; `prefers-reduced-motion` mellett mozgás nélkül |

A saját bejegyzés szerkesztése / törlése visszavonható toastot ad; a projekt-admin csak olvassa.

### 11.5 M6.5 — Sablonok

| Képernyő | Node | Viselkedés |
|---|---|---|
| Sablon-belépési pontok | `143:22216` | a „New task ▾” menü (task-sablon) és a projektmenü |
| Projekt mentése sablonként | `143:22557` | mi kerül be (szekciók, taskok relatív dátumokkal, altaskok, mezők, címkék, típusok, kártya-beállítás, opcionálisan leírások) és mi nem (felelős, komment, melléklet, idő); workspace-szintű vagy saját |
| Új projekt sablonból | `143:22798` | sablonválasztó a létrehozásnál; az alkalmazás egy lépés, visszavonható |

### 11.6 M6.6 — Együttműködés

| Képernyő | Node | Viselkedés |
|---|---|---|
| Projekt-üzenetek | `144:23287` | bejegyzések, kommentek, reakciók, kitűzés; szerkesztés / törlés a szerzőnek (visszavonható) |
| Projekt-doksik (wiki) | `144:23628` | oldalfa (két szint), task-beágyazás, utolsó szerkesztő, verzióelőzmények; ütközésnél 409 + összevetés-nézet |
| Űrlap-szerkesztő | `145:23561` | mezők, leképezés, cél-szekció, token kikapcsolása / újragenerálása |
| Nyilvános űrlap-oldal | `145:24047` | belépés nélkül, ventCookie, a böngésző nyelve szerint öt nyelven; honeypot, nincs captcha; köszönő-állapot, korlát-túllépési és hiba-állapot |
| Proofing képen | `145:24140` | pin a kép egy pontjára, komment-szál, „Altaskká alakítás” |

### 11.7 M6.7 és M6.8 — Értesítések és integrációk

| Képernyő | Node | Viselkedés |
|---|---|---|
| Beállítások · Értesítések | `136:16693` | push-feliratkozás eszközönként, csendes órák és munkanapok, összefoglaló gyakorisága (napi / heti) |
| Böngésző-értesítés és heti összefoglaló e-mail | `146:25502` | a push szövege nyelvesített, task-tartalom nélküli sor + link; az e-mail: ma esedékes, lejárt, nekem kiosztott, említések, státuszjelentések |
| Beállítások · Integrációk | `136:17085` | ICS-feed (újragenerálás, visszavonás, projekt-szűrő, leírás kapcsoló), saját e-mail-cím a taskhoz, saját Google-fiók (visszavonható) |
| Workspace-beállítások · Integrációk (admin) | `146:24278` | Google Drive be / ki (owner / admin), engedélyezett domain-ek; AI-asszisztens be / ki + havi keret |
| Google Drive-link a taskhoz | `146:24601` | a Picker a tag saját fiókjával; hivatkozás-kártya (név, ikon, típus, ki csatolta); mappánál a Drive mappára nyit; kikapcsolt workspace-ben sima link |

Állapotok: a push engedély megtagadva / nem támogatott böngésző érthető szöveggel; token csak a
létrehozáskor látszik teljesen (ICS-URL, e-mail-cím), utána maszkolt.

### 11.8 M6.9 — Claude AI-asszisztens

| Képernyő | Node | Viselkedés |
|---|---|---|
| Claude AI · prompt → terv | `148:24987` | belépés: ⌘J, ✨ a topbaron, ⌘K „Ask ventTask…”; a terv checklist, az ismeretlen ember / projekt a soron jelölve |
| Claude AI · változás-előnézet + visszavonás | `148:25288` | módosításnál előtte → utána tábla; „Alkalmaz” (semmi nem mentődik előtte); egy visszavonás-toast a teljes tervre (60 s) |
| Workspace-beállítások · Integrációk | `146:24278` | admin kapcsoló és havi keret |

Állapotok: kikapcsolt workspace (a belépési pontok nem jelennek meg), keret-túllépés, 50 változás fölötti
terv, hiba (az egész terv visszagördül, hibatoast). A felület szövegei i18n-kulcsok; a kimenet a prompt
nyelvén születik.

### 11.9 Közös szabályok

- Minden új szöveg öt nyelven; DE / RU csonkolás nélkül; ICU-többesszám (RU).
- Optimista felület hibatoasttal; destruktív művelet visszavonható toast; natív `prompt` / `alert` /
  `confirm` és böngésző-kontextusmenü az app-felületen nincs (szövegmező kivétel).
- a11y: WCAG-audit minden új képernyőn, sötét és világos témán; asztali és mobil Playwright-képek.
- Új billentyűk (a `?` lapon, a `useHotkeys`-ból): `[` oldalsáv, `?` lap, ⌘J asszisztens, `F` fókuszmód,
  Shift+F10 kontextusmenü, ⌘K a link-popoverben. Egybetűs billentyű csak szövegmezőn kívül él (9. fejezet).

### 11.10 M7 — Nézetek, API és automatizáció, együttműködés, AI, doksik

> A tulajdonos döntése (2026-12-01); a scope: spec 24. fejezet. A képernyők a Figma `26 · ventTask` oldalának
> **21. sorában** vannak (a koordinátor rajzolta a meglévő komponensekből; teljes táblázat: `docs/design/README.md`
> „M7”). A „Dev notes” 1–5 pontjai kötelező elfogadási kritériumok. **Állapot: M7.0–M7.14 megépült.** Közös
> eltérés minden csomagban: a Figma `text/tertiary` szövegei `text/secondary` színt kaptak (WCAG 1.4.3, H43 mintája).
> A 21. sor sorkerete: `167:26609`.

| Képernyő | Node | Viselkedés |
|---|---|---|
| Több felelős · választó, avatar-stack (M7.2a) | `182:28544` | többes választó (keresés, sorrend húzással és billentyűvel, elsődleges jelölés, Hozzám rendelés, Mind törlése, 20-as korlát); avatar-stack max. 3 + „+N” a kártyán, listán, panelen; telefonon alsó lap; optimista írás, 409-nél info-toast |
| Doksi · sablonválasztó, Mentés sablonként, kép és melléklet (M7.2) | `167:26654` (+ `157:26454`, `157:26298`) | „From template” az üres projekten és az „Új oldal ▾” menüben; kép-csomópont hat állapota (uploading / scanning / clean / infected / removed / unavailable); csatolmány-chip; 422-toastok; hibánál a csomópont kikerül + toast |
| Mentett nézetek (M7.3) | `167:26610` | „Nézetek ▾” pirula (SZEMÉLYES / MEGOSZTVA, Alapnézet sor), mentés-párbeszéd, „Módosítva” jelvény, kezelő párbeszéd, `?view={id}`; nem elérhető nézet → figyelmeztető sáv + alapnézet |
| Táblázat (M7.4) | `167:26614` | oszlopválasztó, fejlécmenü (rendezés max. 3 szint, csoportosítás, elrejtés, mozgatás Alt+←/→), szélesség 48–640 px (húzás vagy ←/→), ragadós fejléc + rögzített Cím, ablakozott sorok; billentyűzet: nyilak, Enter, Esc, Tab, Shift+Szóköz; csak olvasható cella lakattal; telefonon vízszintes görgetés |
| Timeline (M7.5) | `167:26618` | sáv / pötty / rombusz, Nap · Hét · Hónap zoom, Ma gomb, függőségi nyilak, ütközés danger színnel + riasztó ikon, húzás egész napokra szellemmel, Alt+←/→ (nap) és Shift+Alt+←/→ (hossz), Ütemezetlen fiók; telefonon csak olvasható |
| API-kulcsok (M7.6) | `167:26622` | táblázat (tag) / kártyák (owner, admin); létrehozó dialógus, egyszeri felfedés (Másolás → Másolva, bezárás előtt kérdez), visszavonás megerősítés nélkül 10 s Visszavonás-toasttal |
| Webhookok (M7.7) | `167:26626` | lista (Active / Failing / Disabled), szerkesztő, titok-kártya (maszk + szem + Másolás, rotáció figyelmeztetéssel), auto-kikapcsolt kártya (Teszt-ping, Újra bekapcsolás), kézbesítési napló (All / Failed), telefonon kártyás sorok |
| Automatizációk (M7.8) | `167:26630` | lista kapcsolóval, „Amikor … → …” összefoglaló, Szünetel · hurok / jogosultság sorok, szerkesztő (WHEN / IF n / 5 / THEN n / 5), futásnapló (All / Failed / Conflicts), olvasó módban lakat |
| Nyilvános board-link (M7.9) | `167:26634` | megosztás-párbeszéd (kapcsoló, link + Másolás, „Mi látszik”, Új link, Kikapcsolás), nyilvános oldal (két téma, telefonon összecsukható szekciók, „Csak olvasható” jelvény, „Made with ventTask” lábléc), egységes 404 oldal |
| Közös leírás-szerkesztés (M7.10–11) | `167:26638` | presence-sor, színes kurzor névcímkével (telefonon csak szín), Szinkronban · Mentés · Offline · Újrakapcsolódás jelvény, reset-toast, olvasó mód lakattal, jogvesztés-kártya „Panel bezárása” gombbal |
| AI · altask-bontás és összefoglaló (M7.12) | `167:26642` | ✨ a panel fejlécében és a ··· menü első két tétele; bontás-előnézet jelölőnégyzetekkel → „Alkalmaz N” → Visszavonás-toast (60 s); összefoglaló-kártya („AI által készített”, Másolás, Beszúrás kommentként); töltés Stoppal; hiba / napi / havi limit / kikapcsolt / nincs beállítva kártyák; „AI által segített” jelvény |
| Másolás másik munkaterületre (M7.13) | `167:26646` | panel ··· menü (egy workspace-nél letiltva indokkal; vendégnek nincs), párbeszéd: munkaterület / projekt / szakasz, öt opció, „Csak megtekintés” projekt inline hibával, siker-toast Megnyitással, kimaradt mezők info-toastja |
| Claude-projekt link (M7.14) | `167:26650` | chip a projektfejlécben és a task-panel címe alatt (szerkesztőnek menü: Open in Claude, Copy ventTask link, Edit link…, Unlink + Visszavonás; olvasónak sima link + lakat), szerkesztő-párbeszéd inline hibával |

Állapotok minden képernyőn: üres, betöltő (skeleton), hiba (Újra gombbal). **Eltérések a Figmától (a kód az érvényes):**
a link-visszavonás és -kikapcsolás megerősítő dialógus helyett Visszavonás-toast (4. szabály); a Timeline-ban előző /
következő gomb a „Dec 1 – 14” helyett, nincsenek altask-sorok, a hónap-zoom napszélessége 6 px; a CRDT „Mentés…”,
„Kapcsolódás…” és „Nincs szinkronban” sorának nincs saját Figma-kerete; a ··· menü AI-tételei ikon és elválasztó nélkül
(`VtMenuItem` korlát); a fejléc Claude-chipje legfeljebb 6×`space-8` széles, az olvasó lakat-megjegyzése tooltip;
a Táblázat „Followers” oszlopa kimaradt; a mentett nézetek menüjében „Alapnézet” sor van (a Figmában nincs); a
választó a board- és listasorban nem zárolja a privát projekt nem-tagjait (a szerver 422-je véd).
**Hiányzó keret:** doksi-lomtár (M6, H69).
