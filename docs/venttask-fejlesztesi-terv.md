# ventTask — Fejlesztési terv

**Verzió:** 1.0 · **Dátum:** 2026-11-25 · **Owner:** Tamás
**Kapcsolódó:** `venttask-specifikacio.md` (mit építünk) · `venttask-uiux-terv.md` + Figma
`26 · ventTask` (hogyan néz ki) · `CLAUDE.md` (hogyan dolgozunk) · `docs/adr/` (miért így)

> Ez a dokumentum a végrehajtás: fázisok, **paste-ready Claude Code promptok**, Definition of Done,
> review gate-ek. A sorrend kötött; fázist nem ugrunk át; fázis végén a `main` zöld, különben nem
> kezdünk újat. Minden külső függőség **Null-driverrel** indul, hogy a rendszer hitelesítő adatok
> nélkül is építhető és futtatható legyen; az élesítés emberi döntés (`*_LIVE` flag), amit a runner
> soha nem billent át magától.
>
> **v1 = M0–M5** (≈ 19–23 hét, egy fejlesztő Claude Code-dal és a `venture-kit` agent-hálózattal,
> Mac mini host). **v1.1 = M6** (backlog).

---

## 1. Kiindulás és újrahasznosítás

### 1.1 Stack

A kanonikus Venture stack, eltérés nélkül: **Laravel 12 (PHP 8.3) moduláris monolit · Vue 3 +
TypeScript + Inertia · PostgreSQL 17 · Redis + Horizon · Reverb · Meilisearch · Caddy · Docker
Compose · Wasabi EU**. Prod: a **Products box** (`task.ventureco.app`), saját adatbázissal és
DB-szereppel. Dev: `dev.task.ventureco.app` (`noindex` + Basic Auth).

### 1.2 Újrahasznosítási térkép

| Forrás | Mit veszünk át | Teendő |
|---|---|---|
| `@venture/design` | tokenek, `.vt-glow-line` | **új token: `app/task` `#FFE14D`**, `--vt-motion-*` tokenek, `:lang(ru)` címsor-fallback — külön PR a `venture-design` repóban (M0.5). A Unified UI v2 tokenek bevezetése előfeltétel |
| `@venture/ui` | `VtButton`, `VtInput`, `VtSelect`, `VtCheckbox`, `VtToggle`, `VtModal`, `VtTable`, `VtBadge`, `VtTabs`… | **hiányzik és ide épül vissza:** `VtToast` + `useToast()`, `VtDrawer`, `VtPopover`/`VtMenu`, `VtDatePicker`, `VtAvatarStack`, `VtKbd`, `VtStepper`, `VtSkeleton`, `VtCommandPalette` — külön PR a `venture-ui` repóban (M0.5) |
| `venture/socialite-ventsso` | OIDC Auth Code + PKCE, `sub`, `rolesForApp()` | OIDC kliens: `venttask` |
| ventSSO | szervezetek = workspace-ek, tagság, meghívó, `locale` claim | `IdentityDirectory` interfész; `VentSsoDirectory` + `FakeDirectory`. A szervezeti API (v1.3) állapota M0.1-ben ellenőrizendő |
| ventMail | minden e-mail | `Mailer` interfész; `VentMailDriver` + `NullMailer` (log + TODO) |
| ventPay | előfizetés, ülések, entitlementek | `Billing` interfész; `VentPayBilling` + `NullBilling` (minden entitlement „Team") |
| ventSec | fájl-scan, audit-továbbítás | `MalwareScanner` interfész; `VentSecScanner` + `NullScanner` (→ `unscanned`) |
| ventCookie | consent a nyilvános oldalakon | script-beágyazás; az appban nincs követő süti |
| Wasabi EU | fájlok | `FileStorage` interfész; `WasabiS3Storage` + `FakeStorage`; később `VentVaultStorage` |
| `@venture/kms` | az Asana-token envelope-titkosítása | crypto PR → `venture-security` 2. reviewer |
| Vemlo / VentLoyal minták | RLS-bizonyítás, levezetett idempotenciakulcs, outbox, `check:i18n` | ADR-ként átvéve, nem kódként |
| ventSupport Board, ventHub ⌘K | board- és paletta-minták a Figmában | a közös komponensek a `venture-ui`-ban egyesülnek |

---

## 2. ADR-ek (M0-ban megírandók)

| ADR | Döntés |
|---|---|
| 0001 | Kanonikus Laravel + Vue/Inertia stack; Products box |
| 0002 | **Több workspace:** az aktív workspace az URL-ben (`/w/{slug}`); RLS `workspace_id = ANY(app.workspace_ids)`; két kontextus (workspace-scoped, személyes-átívelő); a lista mindig szerveroldalon számolt |
| 0003 | Projekt-láthatóság második rétegként (Policy + scope); más workspace erőforrása 404 |
| 0004 | Task ↔ projekt kapcsolótábla (`project_tasks`) szekcióval és tört indexű `position`-nel |
| 0005 | Visszavonás mint elsőrangú művelet: minden destruktív Action `UndoToken`-t ad (8 s felületi, 60 s szerveroldali érvényesség) |
| 0006 | `FileStorage` interfész, v1-ben Wasabi EU; ventVault-driver később — időben korlátos kivétel az „egy képesség — egy gazda" alól |
| 0007 | Egyedi mezők típusos értéktáblában (`task_field_values`), nem JSON-ban |
| 0008 | **i18n:** ICU MessageFormat, forrás `lang/{en,hu,de,ru,es}`; mind az öt nyelv a v1-ben; `check:i18n` blokkoló CI-lépés; a gyors felvétel értelmezője nyelvenkénti adattáblából dolgozik |
| 0009 | Importer-interfész (`detect`, `preview`, `plan`, `run`); `external_refs` az idempotens újraimporthoz; futásonkénti visszavonás |
| 0010 | Az Asana-token csak a futás idejére, envelope-titkosítva; logban soha |
| 0011 | Nincs AI a v1-ben |
| 0012 | Valós idő: Reverb, mezőszintű utolsó-írás-nyer verziószámmal; a leírás zárolás-jelzéses, CRDT nélkül |
| 0013 | Entitlement „fails open": 72 órás türelmi idő; túllépésnél csak olvashatóvá válás, törlés soha |

---

## 3. `CLAUDE.md` — a repó alkotmánya

```markdown
# ventTask — projekt-alkotmány

Feladat- és projektkezelő SaaS a Venture családban. task.ventureco.app. Több workspace, öt nyelv.
Az aktuális fázis és scope: PHASE.md.

## Melyik dokumentum dönt
1. CLAUDE.md  2. docs/adr/  3. docs/venttask-specifikacio.md
4. docs/venttask-fejlesztesi-terv.md, docs/venttask-uiux-terv.md, Figma „26 · ventTask"
Vizuális kérdésben a Figma dönt (node-térkép: docs/venttask-uiux-terv.md 3. fejezet).

## Stack
Laravel 12 (PHP 8.3) moduláris monolit app/Modules/<Name> · Vue 3 + TS + Inertia · PostgreSQL 17 ·
Redis + Horizon · Reverb · Meilisearch · Caddy · Docker Compose · Wasabi EU.
UI: @venture/design + @venture/ui — saját design token TILOS.
Login: venture/socialite-ventsso. Saját users/password tábla NINCS.

## Modulok
Platform · Tenancy · Accounts · Projects · Tasks · Fields · Collaboration · Files · Notifications ·
Search · Import · Export · Billing · Localization · Realtime
Modul csak Domain\Contracts-on, domain eventen vagy Application\Queries-en át hívhat másikat.

## A tíz nem felülírható szabály
1. Bérlőizoláció RLS-sel: minden bérlői tábla workspace_id + policy. Az app.workspace_ids listát
   KIZÁRÓLAG a szerver számolja a tagságból. Más workspace erőforrása 404. A
   tests/Architecture/TenantIsolationTest valódi PostgreSQL-en fut.
2. Privát projekt és privát task a workspace-en belül is csak a jogosultnak: Policy + scope,
   route-bejáró kontrakt-teszttel.
3. Egy képesség — egy gazda: identitás ventSSO, e-mail ventMail, fizetés ventPay, consent
   ventCookie, scan ventSec. Egyiket sem építjük újra. Minden külső hívás interfész mögött,
   Null-driverrel.
4. Minden destruktív művelet visszavonható (UndoToken) vagy megerősítő dialógust kap — a lista
   zárt: workspace törlése, lomtár ürítése, import elvetése, tag eltávolítása.
5. Minden felhasználói szöveg fordítási kulcs, mind az öt nyelven (en, hu, de, ru, es). Összefűzött
   mondat TILOS. `make check:i18n` pirosra blokkol.
6. Optimista felület: a kliens azonnal mutat, hiba esetén visszaugrik és hibatoastot ad. Néma hiba
   TILOS.
7. Task-módosítás If-Match verzióval; ütközés 409 az aktuális állapottal.
8. Az import idempotens (external_refs), futásonként visszavonható, értesítést nem küld.
9. Fájl: feltöltés presigned URL-re, letöltés mindig attachment, előnézet csak clean állapotban.
10. Entitlement-túllépés soha nem töröl és nem zár ki: csak olvashatóvá tesz.

## Soha ne
- titkot a repóba vagy logba; az Asana-tokent a futás végén túl megtartani
- személyes adatot sima szövegként logba (azonosítót logolj)
- nyers HTML-t tárolni vagy renderelni (Tiptap JSON allowlist)
- üzleti logikát kontrollerbe (Action osztály az egyetlen hely)
- megosztott csomagot (@venture/*) ebből a repóból szerkeszteni
- *_LIVE flaget átbillenteni; Null-drivert élesre cserélni emberi jóváhagyás nélkül
- AI-hívást bekötni (v1-ben nincs)
- scope-ot bővíteni magadtól — ha nincs a specben, kérdezz

## Munkamódszer
Superpowers. „Teszt előbb" → PLAN → jóváhagyás → kis lépések → make check → coderabbit
(+ aikido + nightvision: auth, jogosultság, fájl, import, webhook) → RLS, token, jogosultsági
mátrix: venture-security 2. reviewer.
make check = pint + larastan 6 + pest (párhuzamos) + vue-tsc + vitest + check:i18n + architektúra-tesztek.

## Konvenciók
ULID · UTC tárolás, felhasználói időzóna megjelenítés · „egész napos" határidő DATE típus ·
strukturált JSON log (workspace_id, request_id, event) · hibaformátum { message, errors, code } ·
Idempotency-Key minden nem-idempotens POST-on · cursor-lapozás · /api/v1.
```

---

## 4. Repó-váz

```
venttask/
├─ CLAUDE.md · PHASE.md · BACKLOG.md · HUMAN-QUEUE.md · README.md · Makefile
├─ docker-compose.yml · Caddyfile · bootstrap.sh        ← overlay: rsync --ignore-existing
├─ .claude/ (venture-kit) · .claude/rules/              ← útvonal-szűrt szabályok
├─ app/Modules/
│  ├─ Platform/        audit, idempotencia, outbox, feature flag, UndoToken
│  ├─ Tenancy/         workspaces, members, invitations, invite_links, WorkspaceContext, RLS
│  ├─ Accounts/        user_profiles (locale, timezone), IdentityDirectory
│  ├─ Projects/        projects, sections, members, templates, favorites, view_preferences
│  ├─ Tasks/           tasks, project_tasks, followers, dependencies, recurrences, my_day, trash
│  ├─ Fields/          labels, custom_fields, options, values
│  ├─ Collaboration/   comments, reactions, mentions, activities
│  ├─ Files/           attachments, upload_sessions, FileStorage, MalwareScanner
│  ├─ Notifications/   notifications, preferences, outbox, digest, Mailer
│  ├─ Search/          Meilisearch indexelők, ⌘K
│  ├─ Import/          Importer, AsanaFile, AsanaApi, GenericCsv, external_refs
│  ├─ Export/
│  ├─ Billing/         entitlements, usage, Billing interfész
│  ├─ Localization/    nyelvkezelés, QuickAddParser adattáblák
│  └─ Realtime/        Reverb csatornák, jelenlét
│     └─ <Modul>/{Domain,Application,Http,Infrastructure,Database,Providers,Tests,README.md}
├─ lang/{en,hu,de,ru,es}/*.json
├─ resources/js/
│  ├─ app/ (shell, router, workspace-váltó) · pages/ (MyDay, Inbox, Project/{List,Board,Calendar},
│  │   Settings/*, Import/*, Onboarding/*) · components/ (TaskRow, TaskCard, TaskDrawer,
│  │   QuickAdd, MomentumLine) · composables/ (useUndo, useOptimistic, usePresence, useHotkeys)
│  └─ mobile/ (fülsáv, lapok)
├─ docs/ (spec, fejlesztési terv, UI/UX terv, adr/, api/openapi.yaml, prompts/, design/README.md,
│         fixtures/asana/*.csv|json, runbooks/)
└─ tests/
   ├─ Architecture/{TenantIsolation,ModuleBoundaries,NoRawHtml,NoDirectMail,I18nCoverage}Test.php
   ├─ Contract/{FileStorage,Mailer,Billing,IdentityDirectory,Importer}ContractTest.php
   ├─ Permission/RoleMatrixTest.php              ← táblázatos: szerep × művelet
   └─ e2e/ (Playwright; nyelvenkénti képernyőképek)
```

---

## 5. Munkamódszer és fázistérkép

```
git switch -c feat/mN-<nev>
  → /teszt-elobb (piros tesztek az elfogadási kritériumokból)
  → prompt (6–11. fejezet) → PLAN → jóváhagyás
  → kis lépések → make check → /pr-kapu → commit + push (draft PR, auto-merge nincs)
```

| Fázis | Cél | Becslés |
|---|---|---|
| **M0** | Alap: repó, ventSSO, több workspace + RLS, i18n-váz öt nyelvvel, primitívek, design-alap | 3 hét |
| **M1** | A mag: projekt, szekció, task, Lista + Board, task-panel, Saját napom, gyors felvétel, Undo, valós idő | 5 hét |
| **M2** | Együttműködés: komment, említés, aktivitás, fájlok, értesítések + Inbox, e-mailek, kereső | 4 hét |
| **M3** | Csapat és szerkezet: tagok, meghívók, szerepek, vendég, projektbeállítások, egyedi mezők, címkék, ismétlődés, Naptár, lomtár | 4 hét |
| **M4** | Asana-import (fájl + API) és export | 3 hét |
| **M5** | SaaS-élesítés: ventPay, onboarding, limitek, mobil, a11y, teljesítmény, **a Venture Asana-fiókjainak kiváltása** | 3–4 hét |
| **M6** | v1.1 backlog | — |

**Review gate-ek:** coderabbit minden PR-en · aikido + nightvision: auth, jogosultság, fájl,
import, webhook · `venture-security` 2. reviewer: RLS-policy, szerep-mátrix, Asana-token ·
Playwright: fő folyamatok, nyelvenként · Figma-egyezés (`/mockup-verify` a node-térkép szerint)
minden UI-PR-en.

---

## 6. M0 — Alap

**Cél:** be lehet lépni ventSSO-val, workspace-t létrehozni és váltani; az adatbázis bizonyíthatóan
izolál; a felület öt nyelven tud megszólalni; a shell a Figma szerint renderel. Üzleti funkció
még nincs.

### M0.1 — Tények és előfeltételek (nem kód, blokkoló)

1. Valódi Asana-export a saját fiókból: 2–3 projekt CSV **és** JSON → `docs/fixtures/asana/`
   (személyes adat kitakarva). Az oszlop- és mezőkészlet a spec 11. fejezetébe.
2. Asana API: sebességkorlát, csatolmány-URL élettartam, PAT-jogosultságok.
3. ventSSO szervezeti API (létrehozás, meghívó, `membership.changed`, szerep és `locale` a
   tokenben) — ha nem él, a `FakeDirectory`-val haladunk, és a `HUMAN-QUEUE.md` rögzíti.
4. ventPay ülésalapú előfizetés; ventSec scan API; Wasabi bucket + CORS.
5. Space Grotesk webfont cirill jelkészlete.
6. ADR-0001…0013 megírása; a 0002, 0005, 0008 Tamás jóváhagyásával.

### M0.2 — Repó, konténerek, CI

```
Olvasd el: CLAUDE.md, spec 3., 15., 19. fejezet, ez a terv 1–4. fejezet.

CÉL: tiszta gépen a `make init` felállítja a stacket, a /up zöld, a modulhatárok kikényszerítettek.

TESZT ELŐBB:
- /up 200; /up/integrations 200 (Null-driverekkel minden "unknown", nem hiba)
- ModuleBoundariesTest: modul nem hivatkozik másik modul Application/Infrastructure névterére
- NoDirectMailTest: nincs Mail::send / SMTP-konfiguráció az app/ alatt
- ServiceProvider smoke teszt minden modulra

IMPLEMENTÁCIÓ: Laravel 12 a meglévő repóba (bootstrap.sh overlay), app/Modules váz, docker-compose
(app, horizon, scheduler, reverb, postgres 17, redis, meilisearch, caddy), Vite + @venture/design +
@venture/ui git-dependency, Pint + Larastan 6 + Pest + vue-tsc + vitest, `make check`, GitHub
Actions (check + docker build + GHCR image).

TILOS: saját design token; bármi az M0.3+ scope-jából.
```

### M0.3 — ventSSO, több workspace, RLS · *Gate: venture-security*

```
Olvasd el: docs/adr/0002, 0003; spec 5.1, 5.5, 15.2.

CÉL: ventSSO-login; a felhasználó több workspace tagja lehet eltérő szereppel; az aktív workspace
az URL-ben; az adatbázis RLS-sel izolál; más workspace erőforrása 404.

TESZT ELŐBB:
- OIDC callback: user_profile létrejön (sub az elsődleges kulcs), a locale claim átvéve
- workspace_members a ventSSO-tagságból tükröződik; szerep: owner|admin|member|guest
- /w/{slug}/… csak tagnak; nem tagnak 404 (NEM 403); route-bejáró teszt minden útvonalra
- KRITIKUS (valódi PostgreSQL): A és B workspace; U csak A tagja. Workspace-scoped kérésben és a
  személyes-átívelő kontextusban is NYERS SQL-lel sem látja B sorait egyetlen bérlői táblában sem
- az app.workspace_ids listát a kliens nem tudja befolyásolni (fejléc, query, body mind figyelmen
  kívül hagyva)
- az app DB-szerepe nem BYPASSRLS és nem táblatulajdonos; reflexiós teszt: minden tábla
  platform-allowlisten van vagy policy van rajta
- két böngészőfülön két workspace: a kérések nem keverednek (nincs session-szintű „aktív workspace")
- queue job a WorkspaceContextet hordozza (job middleware), nélküle nem fut
- új workspace létrehozása → IdentityDirectory::createOrganization; ingyenesből fiókonként max. 3
- NEGATÍV: nincs users tábla, nincs password oszlop

IMPLEMENTÁCIÓ: Tenancy + Accounts modul; WorkspaceContext; SetWorkspaceScope middleware
(SET LOCAL app.workspace_ids egy tranzakcióban); Schema::workspaceTable() helper a policyvel;
globális Eloquent scope második vonalként; IdentityDirectory (VentSso + Fake).

TILOS: 403 workspace-sértésre; a teszt SQLite-on; aktív workspace sessionben.
```

### M0.4 — i18n-váz · *ADR-0008*

```
Olvasd el: spec 13.6, docs/adr/0008.

CÉL: a felület mind az öt nyelven megszólal; a nyelv fiókszintű és újratöltés nélkül vált.

TESZT ELŐBB:
- check:i18n: minden kulcs megvan en/hu/de/ru/es alatt, nincs üres érték, az ICU-változók egyeznek
- többes szám: az orosz 1 / 2–4 / 5+ alak három külön kimenet (táblázatos teszt)
- dátum, szám, relatív idő a locale szerint (Intl); a hét kezdőnapja felülírható
- nyelvváltás: PATCH /me/profile → a következő Inertia-válasz az új nyelven, reload nélkül
- első belépés: böngésző-nyelv, ha az öt közül való, különben en
- pszeudo-lokalizáció (?locale=xx): minden látható szöveg kulcsból jön — Playwright bejárás
- architektúra-teszt: a resources/js alatt nincs literál felhasználói szöveg a sablonokban

TILOS: összefűzött mondatdarab; nyelv workspace-szinten tárolva (az csak alapérték a meghívókhoz).
```

### M0.5 — Design-alap és shell · *PR a `venture-design` és `venture-ui` repóban is*

```
Olvasd el: docs/venttask-uiux-terv.md 2–4., 6–7. fejezet; Figma 112:736, 112:1176, 120:9280, 120:9547.

A venture-design REPÓBAN: app/task token, --vt-motion-* tokenek, :lang(ru) címsor-fallback (ha a
Space Grotesk cirill hiányos).
A venture-ui REPÓBAN (tesztekkel, storyval): VtToast + useToast() (hat típus, verem, összevonás,
aria-live), VtDrawer, VtPopover/VtMenu, VtDatePicker, VtAvatarStack, VtKbd, VtStepper, VtSkeleton,
VtCommandPalette.
A ventTask REPÓBAN: AppShell (oldalsáv, topbar, workspace-váltó), mobil fülsáv, MomentumLine,
useHotkeys, useUndo.

TESZT ELŐBB:
- VtToast: 8 s Undo visszaszámlálóval, hover megállítja; hiba nem tűnik el; max. 3 látszik;
  2 s-en belüli azonos típus összevonódik; role=status / alert
- workspace-váltó: tagságok, szerep, olvasatlan, függő meghívó; ⌘⇧W; billentyűvel bejárható
- prefers-reduced-motion: minden animáció áttűnésre vagy semmire vált (vitest + Playwright emuláció)
- kontraszt-teszt az app/task tokenre surface/1 és bg/base fölött
- /mockup-verify: shell 1440×900 és 390×844 a Figma szerint, en + de + ru nyelven

TILOS: megosztott csomag szerkesztése az app-repóból.
```

### M0.6 — Primitívek

ULID · `Idempotency-Key` · transactional outbox · append-only `audit_logs` · `UndoToken`
(szerveroldali visszavonás-regiszter) · `Mailer` (`NullMailer`: log + `HUMAN-QUEUE` bejegyzés).

**M0 DoD:** `make init` tiszta gépen · CI blokkol pirosra · RLS-izoláció nyers SQL-lel bizonyítva
mindkét kontextusban · ventSSO-login és workspace-váltás végig megy · `check:i18n` zöld öt nyelven
· a shell és a toast a Figma szerint · ADR-ek a repóban.

---

## 7. M1 — A mag

**Cél:** egy csapat felvesz, rendez, kipipál; a Saját napom él. Komment, fájl, értesítés még nincs.

### M1.1 — Projektek, szekciók, taskok

```
Olvasd el: spec 4., 7.1, 8.1, 8.5, 15.; docs/adr/0003, 0004.

TESZT ELŐBB:
- Project, Section, Task CRUD RLS alatt; láthatóság workspace|private (Policy + route-bejáró)
- egy task több projektben: project_tasks soronként saját szekció és position
- tört indexű position: beszúrás két elem közé egyetlen sort ír; 1 000 egymás utáni beszúrás után
  a sorrend helyes; két párhuzamos áthelyezés nem ront sorrendet
- altask: parent_id; a szülő számlálója számított érték
- If-Match: elavult verzió → 409 az aktuális állapottal
- soft delete → Lomtár (a csatolt altaskokkal együtt), 30 nap után purge job
- projekt-sablonok adatként (5 db), nevük és minta-taskjaik mind az öt nyelven
- teljesítmény: board 500 taskkal p95 ≤ 600 ms (benchmark)

TILOS: section_id a tasks táblán; pozíció egész számként átszámozással.
```

### M1.2 — Lista és Board · *Gate: Playwright + Figma-egyezés*

```
Olvasd el: UI/UX terv 5.3, 5.4; Figma 113:1488, 113:2009, 113:2662, 113:3350.

TESZT ELŐBB (Playwright):
- lista: sorban szerkesztés (cím, felelős, határidő, prioritás); új task szekció alján és Enterrel
- többszörös kijelölés + tömeges sáv: felelős, határidő, áthelyezés, címke, törlés → egy toast,
  egy Undo mindet visszaállítja
- board: húzás oszlopon belül és között; kész-oszlopba ejtve kész, kihúzva újranyit
- billentyűs áthelyezés ⌘↑↓ / ⌘←→, a képernyőolvasó bejelenti az új helyet
- WIP-limit túllépve: badge borostyán, nem tilt
- szűrő / rendezés / csoportosítás felhasználónként és projektenként megjegyződik
- virtualizált görgetés 2 000 sornál 60 fps közelében (Lighthouse / trace)
- optimista művelet szerverhibára visszaugrik és hibatoastot ad

TILOS: megerősítő dialógus törléshez; nézet-specifikus adat.
```

### M1.3 — Task-panel

Figma `114:3248`, `114:5098`. Mezőnkénti azonnali mentés; választók (felelős, dátum, prioritás,
címke-helyőrző, projekt); altaskok; saját URL (`?task=`); `Esc`; fókuszcsapda.

### M1.4 — Saját napom és gyors felvétel

```
Olvasd el: spec 6., 5.5; UI/UX terv 5.1, 5.2; Figma 112:736, 112:1686, 112:1916.

TESZT ELŐBB:
- /me/day?workspace=all: a felhasználó ÖSSZES aktív tagságából, blokkokra bontva; vendégként csak
  a megosztott projektekből; egy workspace-re szűrve csak az
- my_day_date: „ma csinálom" a határidő módosítása nélkül; éjfél után „tegnapról" jelölés
- QuickAddParser — táblázatos teszt nyelvenként (en, hu, de, ru, es), nyelvenként ≥ 25 eset:
  holnap/tomorrow/morgen/завтра/mañana; napnevek és rövidítéseik; „jövő hét"; „dec 3" / „3. Dez.";
  #projekt (ékezet- és kisbetű-független); @név; ! !! !!!; nem egyértelmű bemenet → nincs token
- az angol tokenek minden nyelven működnek
- a felismert token chippé alakul; Backspace visszaalakítja
- lendületvonal: 0/0, 3/8, 8/8 állapot; aria-label szöveggel
- Playwright: Q → cím → Enter ≤ 10 s; a task megjelenik a Mában

TILOS: AI az értelmezőben; nyelvi szabály kódban (adattábla kell).
```

### M1.5 — Undo és valós idő

`UndoToken` minden destruktív Actionön; `POST /undo/{token}`; `⌘Z`. Reverb: `project.{id}`,
`user.{id}`, jelenlét; más kliens változása ≤ 1 s; mezőszintű ütközés információs toasttal;
offline sor és újracsatlakozás (Figma `121:9510`).

**M1 DoD:** első task medián ≤ 60 s (5 fős moderált teszt) · Lista/Board/panel a Figma szerint ·
Undo minden destruktív műveleten · két kliens között élő szinkron · az átívelő Saját napom
izolációs tesztje zöld · a gyors felvétel öt nyelven · `make check` zöld.

---

## 8. M2 — Együttműködés

| Csomag | Lényeg | Figma |
|---|---|---|
| **M2.1 Kommentek, említés, aktivitás** | Tiptap JSON allowlisttel (NoRawHtmlTest); `@` és `#`; szerkesztés, törlés nyommal, reakció, kitűzés; `activities` append-only | `114:4199` |
| **M2.2 Fájlok** | `FileStorage` + Wasabi presigned multipart; `MalwareScanner`; állapotgép; bélyegkép csak `clean`-re; kvóta | `115:4229` |
| **M2.3 Értesítések és Inbox** | outbox, levezetett kulcs, 15 perces komment-összevonás; átívelő Inbox; beállítások; némítás | `112:2959`, `117:8741` |
| **M2.4 E-mailek** | ventMail-sablonok öt nyelven (meghívó, említés/hozzárendelés, napi összefoglaló); a címzett nyelvén | `122:12242–12317` |
| **M2.5 Kereső és ⌘K** | Meilisearch; „This workspace / All workspaces"; privát elemek szűrése tokenben + szerveroldali utóellenőrzés | `112:2417` |

```
M2.2 közös promptrész — TESZT ELŐBB:
- a szerver soha nem proxyz fájlt; a presigned URL 5 percig él és egy objektumra szól
- a kulcsban nincs eredeti fájlnév; letöltés mindig Content-Disposition: attachment
- állapotgép: pending → clean | infected | unscanned; infected nem tölthető le senkinek
- NullScanner mellett minden fájl unscanned, előnézet nélkül, újrapróbálva
- kvóta-túllépés: az új feltöltés 402, meglévő fájl érintetlen
- FileStorage contract-teszt: WasabiS3Storage (MinIO a CI-ban) és FakeStorage

M2.3/2.5 — TESZT ELŐBB:
- az átívelő Inbox és a „minden workspace" keresés csak aktív tagságból ad vissza (izolációs teszt)
- saját műveletről nincs értesítés; ugyanaz az esemény kétszer nem megy ki (újrafuttatott worker)
- e-mail nyelve = a címzett locale-ja; meghívónál a meghívó által választott
```

**M2 DoD:** értesítés → Inbox p95 ≤ 3 s · keresés p95 ≤ 100 ms · nincs e-mail az
outboxon és a `Mailer`-en kívül · fájl-állapotgép tesztelve mindkét scannerrel.

---

## 9. M3 — Csapat és szerkezet

| Csomag | Lényeg | Figma |
|---|---|---|
| **M3.1 Tagok, meghívók, szerepek** · *venture-security* | e-mailes meghívó (több cím, nyelv, projektek), meghívó-link domain-szűkítéssel, függő meghívók; szerepváltás; eltávolítás taskátadással; kilépés; tulajdon átadása | `116:6744–8766`, `119:8841` |
| **M3.2 Jogosultsági mátrix** · *venture-security* | `RoleMatrixTest`: minden (workspace-szerep × projekt-szerep × művelet) cella egy eset; vendég csak megosztott projektet lát | `116:8058`, `119:9235` |
| **M3.3 Projektbeállítások** | általános, tagok, szekciók (kész-oszlop, WIP), archiválás, törlés | `115:5565–6271`, `116:5388` |
| **M3.4 Egyedi mezők és címkék** | 7 mezőtípus típusos értéktáblában; szűrhető, rendezhető; címkék kezelése és összevonása | `115:6271`, `116:6362` |
| **M3.5 Ismétlődés és függőség** | RRULE-részhalmaz; a következő példány kipipáláskor, `recur:{task_id}:{occurrence}` kulccsal; „erre vár" jelölés | `114:5098` |
| **M3.6 Naptár** | havi és heti; húzás; ütemezetlen fiók | `113:4120`, `113:4567` |
| **M3.7 Lomtár** | visszaállítás, végleges törlés, lejárat | `116:5931` |

```
M3.1 — TESZT ELŐBB:
- „ventTask kezdeményez, ventSSO materializál": a tagság csak a ventSSO visszaigazolására jön létre
- meglévő ventSSO-fiók meghívása új workspace-be: nem jön létre új fiók, a tagságok száma nő
- a meghívó csak a megcímzett e-mail-címmel fogadható el; lejárt/visszavont → külön állapot
- ülés-limit: a meghívó elmentődik, nem bukik; vendég a keretig nem foglal ülést
- eltávolításkor a nyitott taskok átadása vagy felelős nélkül hagyása kötelező választás
- az utolsó tulajdonos nem léphet ki és nem távolítható el
- minden szerep- és tagságváltozás audit_logs sorral
```

**M3 DoD:** a `RoleMatrixTest` teljes és zöld · vendég egyetlen nem megosztott erőforrást sem ér el
(route-bejáró) · ismétlődő task dupla kattintásra sem duplikál · Naptár a Figma szerint.

---

## 10. M4 — Asana-import és export

```
Olvasd el: spec 11. TELJESEN; docs/adr/0009, 0010; docs/fixtures/asana/; Figma 118:7908–9968.

CÉL: a Venture Co Group összes Asana-projektje veszteségmentesen átjön, darabszámra egyezően.

TESZT ELŐBB:
- Importer contract-teszt: AsanaFileImporter (CSV + JSON), AsanaApiImporter, GenericCsvImporter
- detect: formátum, kódolás (UTF-8, UTF-8 BOM, Windows-1250), elválasztó; rossz fájl → érthető hiba
- a VALÓDI fixture-ökön: taskok, altaskok (tetszőleges mélység), szekciók, dátumok (idővel és
  anélkül), címkék, egyedi mezők típushelyesen; darabszám = forrás
- ember-megfeleltetés: e-mail-egyezés automatikus; meghívás csak kifejezett választásra
- IDEMPOTENCIA: ugyanaz a forrás kétszer → 0 új task, a módosultak frissülnek (external_refs)
- visszavonás: a futás minden létrehozott entitása törlődik; az azóta módosítottakról figyelmeztet
- import alatt nincs értesítés és nincs taskonkénti aktivitás-sor
- API: stories → kommentek eredeti szerzővel és időponttal; meg nem feleltetett szerző „külső
  szerző"; csatolmányok letöltve a FileStorage-ba és átmennek a scanneren; külső link linkként
- API-sebességkorlát: Retry-After tisztelete; megszakítás után checkpointból folytat
- a token envelope-titkosítva; a futás végén törölve (siker ÉS hiba ágon); logban, kivételben,
  Inertia propban nem jelenik meg (__debugInfo maszkol)
- SSRF: az importer csak az Asana ismert hosztjairól tölt le
- részleges hiba nem állítja meg a futást; a jelentés felsorolja
- 10 000 task fájlból ≤ 5 perc; a folyamat Reverb-en élő; a jelentés e-mailben a futtató nyelvén
- export: projekt CSV + JSON; workspace JSON-archívum háttérjobbal; újraimportálva darabszám-egyezés

TILOS: a token megőrzése; meghívó megerősítés nélkül; duplikálás újrafuttatáskor.
```

**M4 DoD:** a Venture **összes** Asana-projektje dev környezetben importálva, 0 eltérés a
darabszámokban · újraimport 0 duplikátum · visszavonás tiszta · `venture-security` jóváhagyta a
token-kezelést.

---

## 11. M5 — SaaS-élesítés

| Csomag | Lényeg | Figma |
|---|---|---|
| **M5.1 Billing** | `Billing` interfész; ventPay előfizetés workspace-enként, ülésszám-változás arányosítva; entitlement-tükör; `subscription.changed` webhook HMAC-kel; 72 órás türelmi idő | `117:6997–7887` |
| **M5.2 Limitek** | lefelé váltáskor projektválasztó; csak olvasható projektek; ülés- és tárhely-limit állapotai | `117:7887` |
| **M5.3 Onboarding** | négy lépés, meghívott-ág, sablon + tanító taskok | `119:8795–9133`, `115:5199` |
| **M5.4 Mobil és PWA** | fülsáv, lapok, húzás hosszú nyomásra, telepíthető | `122:11405–12114` |
| **M5.5 Állapotok** | 404-ek, privát projekt, lejárt munkamenet, új verzió, skeleton | `121:9510–10592` |
| **M5.6 A11y, teljesítmény, biztonság** | WCAG AA audit; a spec 19. budgetjei CI-ban mérve; aikido + nightvision teljes kör; mentés + heti visszaállítás-teszt | — |
| **M5.9 Marketing landing** | nyilvános nyitóoldal belépési övezettel (nav, hero-kártya, záró CTA, mobil ragadós sáv); bejelentkezett és meghívós állapot; öt nyelv; ventCookie; SSR, LCP ≤ 1,5 s | `124:12012`, `125:12347`, `125:12493` |
| **M5.7 Család** | ventHub read API (mai taskok, értesítés-feed); ventCookie a nyilvános oldalakon; ventSec audit-továbbítás | — |
| **M5.8 Átállás** | a Venture csapatainak éles importja, 2 hét párhuzamos futás, majd az Asana-fiókok lemondása | — |

```
M5.1/5.2 — TESZT ELŐBB:
- NullBilling mellett minden működik (Team entitlementek)
- túllépés soha nem töröl és nem zár ki a saját adatból: a kereten felüli projekt csak olvasható
- a ventPay elérhetetlen → az utolsó ismert entitlement 72 óráig érvényes
- egy felhasználó két fizetős workspace-ben két külön ülést foglal; a vendég a keretig nem
- a VENTPAY_LIVE flaget a runner nem billenti át
```

**M5 DoD (= v1 kész):** a spec 22. sikerkritériumai mérve · mind az öt nyelv 100% kulcslefedettség,
0 csonkolt felirat a DE/RU Playwright-képernyőképeken · 0 workspace-ek közti szivárgás · a Venture
Asana-fiókjai kiváltva · `HUMAN-QUEUE.md` üres vagy dátumozott.

---

## 12. M6 — v1.1 backlog

Timeline (Gantt) · Táblázat nézet · automatizációs szabályok · mentett, megosztott nézetek ·
nyilvános API-tokenek és kimenő webhookok · Trello- és monday-import · e-mailből task (ventMail
inbound) · böngésző- és mobil push · csak olvasható nyilvános board-link · valós idejű közös
leírás-szerkesztés · AI (altask-bontás, összefoglaló a közös Claude-rétegen) · ventVault-driver ·
ventSupport / ventOS / ventPost task-integráció · task másolása workspace-ek között.

---

## 13. `HUMAN-QUEUE.md` — induló tételek

| # | Tétel | Mikor blokkol |
|---|---|---|
| H1 | Asana-exportok a fixture-höz (CSV + JSON, 2–3 projekt) | M0.1 |
| H2 | ventSSO: `venttask` OIDC kliens, szervezeti API állapota | M0.3 / M3.1 |
| H3 | Wasabi bucket (`venttask-dev`, `venttask-prod`), CORS, kulcsok | M2.2 |
| H4 | ventMail: sablonok jóváhagyása öt nyelven; `MAIL_LIVE` | M2.4 |
| H5 | DE / RU / ES szövegek anyanyelvi lektorálása | M5 előtt |
| H6 | ventPay: termék és árak (HUF/EUR/USD), `VENTPAY_LIVE` | M5.1 |
| H7 | ventSec scan API végpont és kulcs; `SCAN_LIVE` | M2.2 után bármikor |
| H8 | Név végleges döntése (ventTask / venTask), szerződő entitás, ÁSZF + DPA | M5 előtt |
| H9 | Asana PAT az éles átálláshoz | M5.8 |

---

## Melléklet A — Prompt-sablon

```
Olvasd el: CLAUDE.md, PHASE.md, docs/venttask-specifikacio.md <N>. fejezet,
docs/venttask-uiux-terv.md <M>. fejezet, Figma <node>, docs/adr/<releváns>.

CÉL: <egy mondat, mi legyen igaz a végén>

TESZT ELŐBB:
- <pozitív eset>  - <negatív eset>
- <határeset: több workspace, vendég, nyelv, párhuzamosság, újraküldés>
- <a nem felülírható szabályt védő teszt>

IMPLEMENTÁCIÓ: 1. <modul>/<réteg>: <mit>

TILOS: - <a szabály, amit ez a feladat megsérthetne>  - <a csábító rövidítés>

Írj PLAN-t, mielőtt kódot írnál. Várd meg a jóváhagyást.
```

## Melléklet B — Definition of Done sablon

- [ ] a fázis minden csomagjának DoD-ja teljesül
- [ ] `make check` zöld; fedettség ≥ 80%, a Tenancy / Import / jogosultság modulokban ≥ 95%
- [ ] TenantIsolation, ModuleBoundaries, RoleMatrix, I18nCoverage zöld
- [ ] Playwright-folyamatok zöldek en + hu + de + ru + es nyelven; Figma-egyezés az érintett node-okon
- [ ] coderabbit tiszta; aikido + nightvision tiszta (ha releváns); `venture-security` (ha RLS / szerep / token)
- [ ] spec + UI/UX terv + Figma + ez a terv frissítve, ha a valóság elmozdult (`/spec-sync`)
- [ ] `main` zöld, a fázis tag-elve, `PHASE.md` a következő fázisra állítva
