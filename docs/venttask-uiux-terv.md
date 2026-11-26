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
> funkciók (Timeline, Táblázat, automatizációk).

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
| Képernyő | Node |
|---|---|
| Import · 1 Source | `118:7908` |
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
| Lejárt / visszavont meghívó | onboarding | `119:8841` |
| Csomaglimit, ülés-limit, tárhely | számlázás, meghívó, fájlok | `117:7887`, `115:4229` |

Más workspace erőforrása a felületen is **„nem található"** — soha nem „nincs jogosultság".
