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
> Mac mini host). **v1.1 = M6** (megépült, 12. fejezet). **M7** (13. fejezet): megépült (M7.0–M7.14), a záró review és az e2e lezárult (M7.15), a deploy a tag után.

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
| 0011 | Nincs AI a v1-ben (az ADR-0016 váltja fel az M6.9 asszisztensre) |
| 0016 | AI-asszisztens: csak tervet ad, ember hagyja jóvá (M6.9) |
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
Search · Import · Export · Billing · Localization · Realtime · Api (ADR-0020)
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
- AI-hívást bekötni az M6.9 asszisztensen és az M7.12 altask-bontáson / összefoglalón kívül (ADR-0016, ADR-0025); ott is csak a `ClaudeAssistant` kontraktuson át, `CLAUDE_LIVE` átbillentése nélkül
- scope-ot bővíteni magadtól — ha nincs a specben, kérdezz

## Munkamódszer
Superpowers. „Teszt előbb" → PLAN → jóváhagyás → kis lépések → make check → venture-reviewer
(más kontextus) → RLS, token, jogosultsági mátrix: venture-security 2. reviewer.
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
│  ├─ Api/             api_tokens, webhook_endpoints, webhook_deliveries, SafeHttpClient (M7)
│  ├─ Billing/         entitlements, usage, Billing interfész
│  ├─ Localization/    nyelvkezelés, QuickAddParser adattáblák
│  └─ Realtime/        Reverb csatornák, jelenlét, CRDT (M7)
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
| **M6** | v1.1: hibajavítások, shell és fiók, task-szint, nézetek, idő, sablonok, együttműködés, push, integrációk, AI-asszisztens (12. fejezet) | — |
| **M7** | nézetek (mentett, Táblázat, Timeline), API-kulcs és webhook, automatizáció, nyilvános board-link, közös szerkesztés, AI-bontás / összefoglaló, workspace-közi másolás, doksi-bővítések (13. fejezet) | ≈ 65 munkanap |

**Review gate-ek:** `venture-reviewer` (más kontextus) minden PR-en · `venture-security` 2. reviewer: RLS-policy, szerep-mátrix, Asana-token ·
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
| **M5.6 A11y, teljesítmény, biztonság** | WCAG AA audit; a spec 19. budgetjei CI-ban mérve; teljes biztonsági review-kör (`venture-security`); mentés + heti visszaállítás-teszt | — |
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

## 12. M6 — v1.1

**Cél:** a ventTask élesben, napi használatban is simán működik; a hibák eltűnnek, és a csapat megkapja
a munkaeszközöket, amelyek miatt az Asana / ClickUp / monday / Trello / Notion nem hiányzik. A scope-ot
a tulajdonos 2026-11-29-én bővítette (a webes push és a Claude-asszisztens behúzva); a teljes brief:
`docs/prompts/M6-v1.1.md`, a PLAN és az állapot: `PHASE.md`. A régi M6-backlog **M7** (13. fejezet).

**Munkamódszer (tulajdonosi felülírás, 2026-11-29):** egy ág (`feat/m6-v1.1`), egy nagy csomag, nincs
csomagonkénti PR; a sorrend M6.0 → M6.9; csomagonként „teszt előbb” → kis lépések → `make check`; a
fázis végén egy `venture-reviewer` a teljes ágra és `venture-security` ahol előírt; utána push + deploy.
Az eredeti brief csomagonkénti PR-t, `feat/m6-<n>-<név>` ágat és `m6.0` taget írt — ezek a
felülírás miatt elmaradnak. A prompt „Állj meg és kérdezz” pontjai érvényesek (lásd a fejezet vége).

**Minden csomagra** (a brief „TESZT ELŐBB” blokkja): pozitív és negatív út, több workspace (a 404-szabály
minden új route-on, bejáró-teszt bővítése) · vendég, privát projekt, privát task · `RoleMatrixTest`
bővítése (mappa, sablon, űrlap, státusz, integrációk, approval-döntés, időbejegyzés) · öt nyelv: kulcsok,
ICU-többesszám (RU), DE / RU képek csonkolás nélkül · időzóna-váltás (Europe/Budapest, UTC,
America/Mexico_City) a dátum-, emlékeztető-, ICS- és digest-teszteken · If-Match ütközés minden új
task-módosításon · UndoToken minden új destruktív műveleten · új tábla: `workspace_id` + RLS a
`Schema::workspaceTable()`-lel, `TenantIsolationTest` valódi PostgreSQL-en · nyilvános végpontok (űrlap,
ICS, e-mail-webhook): rate limit, tokenszivárgás-, enumeráció-teszt · a11y: a WCAG-audit minden új
képernyőn, mindkét témán · teljesítmény: a p95-budgetek nem romlanak, új oldal saját chunk, a
csomagméret-őr zöld.

**TILOS (a fázisban):** natív `prompt` / `alert` / `confirm` / böngésző-kontextusmenü az app-felületen
(szövegmező kivétel) · profiladat igazságként a ventTaskban, jelszó / e-mail / 2FA kezelése · `@venture/*`
szerkesztése ebből a repóból · `*_LIVE` flag átbillentése · Google `drive` / `drive.readonly` scope ·
Drive-tartalom letöltése vagy proxyzása · nyers HTML a doksikban, üzenetekben, űrlapokban · AI-hívás az
M6.9-en kívül; a modell eredményének mentése előnézet és jóváhagyás nélkül · a v2 Vászon bármely részének
megkezdése.

**Review-gate:** `venture-security` kell: RLS, szerep, token, nyilvános végpont, külső OAuth, fájl,
bejövő e-mail (a csomagonkénti hozzárendelés: `PHASE.md` táblája).

### M6.0 — Hibajavítások · Figma `129:12433` … `134:15766` (UI/UX 11.0)

**Elsőként.** Mindegyikhez előbb piros teszt (Vitest vagy Playwright), csak utána javítás.

| # | Gyökérok / teendő |
|---|---|
| B1 | `public/favicon.ico` 0 bájt, nincs `<link rel="icon">`. A `scripts/pwa-icons.mjs` generálja: `favicon.ico` (16/32/48), `favicon.svg`, `icon-32.png`; link az `app.blade.php`-ba, a landingra, a jogi, a hiba-, a `/signed-out` és az `/offline` oldalra. Playwright: minden nyilvános és app-oldalon 200-as ikon |
| B2 | A `VtMenu` és a `VtPopover` a `body`-ba teleportál, a `body` nem kap betűtípust. A `resources/css/app.css` a `body`-ra `font-family: var(--vt-font-body)`, szín- és háttér-tokenek. Megvizsgálandó, hogy a `venture-ui` portál-gyökere tokenezett-e; ha nem: PR a `venture-ui`-ban. Regressziós teszt: minden teleportált felület számított `font-family`-je a body-tokené |
| B3 | A `MentionList` a `VtMenu` menüstílusát és pozicionálását kapja (felület, árnyék, sor, kijelölés, billentyűzet; floating, ütközés-kerülés) |
| B4 | `RichTextEditor.vue:114` böngésző-`prompt` → inline link-popover a kijelölés fölött (URL, „Alkalmaz”, „Link eltávolítása”, Esc); `http(s)` és `mailto` allowlist; ⌘K a szerkesztőben. A natív `window.prompt` / `alert` / `confirm` tilos a teljes kódbázisban: ESLint-szabály vagy Vitest-őr |
| B5 | A `Show.vue` `newTask()`-ja szekció nélkül semmit nem csinál, szekcióval csendben „Untitled” taskot vesz fel. Javítás: az aktuális nézet első csoportjába (szekció nélkül „No section”), a panel azonnal nyílik, a cím fókuszban és kijelölve; Lista, Board, Naptár |
| B6 | Közös kétoszlopos rács (fix ikon + címke oszlop, rés `--vt-space-2`, egyforma értékoszlop-kezdet); hosszú DE / RU címke tör. Playwright-kép öt nyelven |
| B7 | Az `AppShell.vue` a `workspaceNav` elemeit beégetett, letiltott `<span>`-ként rajzolja → valódi `Link`, `aria-current`; az Import tagnak a „nem elérhető” állapot marad. Bejáró teszt: mindhárom a jó oldalra visz, minden szerepben |
| B8 | A popover a sticky oldalsávon belül nyílik → a `VtPopover` teleportáljon, `z-index` a `--vt-z-overlay` tokennel. Playwright: minden elem kattintható, semmi nem takarja |
| B9 | A váz: `useContextMenu` composable, közös `ContextMenu` felület (a `VtMenu` stílusa, almenük), Shift+F10 és menü billentyű; szövegmezőben és szerkesztőben a natív menü marad. A tartalom az M6.2-ben |
| B10 | (1) A `deploy/init-env.sh` élesben `FILE_STORAGE_DRIVER=off`-ot ír → minden feltöltés elutasított. (2) Két env-család (`WASABI_*`, `FILES_S3_*`), a driver csak a `FILES_S3_*`-ot olvassa: egy család maradjon, a régi név elavult alias figyelmeztető loggal; `.env.example`, `deploy/README.md`, `init-env.sh` frissítve. (3) Kikapcsolt / hiányos konfigurációnál az „Attach files” érthető állapotot mutat öt nyelven, a feltöltési hiba hibatoast. (4) `php artisan venttask:files:check`: bucket elérés, presign, CORS-preflight az `APP_URL` originről, CSP `connect-src`; az eredmény és a teendő a HUMAN-QUEUE H3-ba. A `*_LIVE` / driver-váltás élesben emberi lépés |
| B11 | Logó és név együtt `Link` a Saját napomra (`/w/{slug}`) |
| B12 | Kézi kapcsoló (oldalsáv-fejléc gomb + `[`): a meglévő 64 px-es rail-mód, 24 px ikonokkal, tooltip-címkével; felhasználónként és eszközönként megmarad (localStorage, try/catch); tableten az alapértelmezés marad; rail-módban a workspace-váltó és a projektlista használható |
| B13 | Csak a hely: avatar-gomb a topbar keresőmezője mellett (a menü az M6.1-ben) |

**DoD M6.0:** B1–B12 zöld teszttel · Playwright öt nyelven, asztalin és mobilon · `make check` zöld.

### M6.1 — Shell, fiók és személyes beállítások · Gate: venture-reviewer + venture-security · Figma `135:15751` … `137:18261` (UI/UX 11.1, spec 23.1)

- **Cél:** avatar-menü, beállítás-modál (hét fül), ventSSO-ba író profil, out of office, téma, kedvencek,
  mappák, ikonok, legutóbb megnyitott, `?` lap.
- **TESZT ELŐBB:** a ventSSO-írás Fake-kel és hibaággal · a profil más felhasználó által nem írható ·
  az OOO-figyelmeztetés felelősválasztáskor · mappa + privát projekt láthatóság · téma-perzisztencia · a
  nyelvváltás menüből, újratöltés nélkül · `?` lap és `useHotkeys` regiszter egyezése.
- **IMPLEMENTÁCIÓ:** `IdentityDirectory::updateProfile(string $sub, array $fields, string $idempotencyKey)`
  (Fake + Null + élő driver a ventSSO Admin / Account API-ján); a `user_profiles` tükör; helyi
  beállítások a `ui_prefs`-ben; a régi settings-URL-ek a modálra irányítanak.
- **Állj meg:** ha a ventSSO egy mezőt nem tud írni (csak olvasható + link, HUMAN-QUEUE, `ventsso` issue-
  tervezet); ha a világos téma a `venture-design`-ban a család többi appjára is hatna (tulajdonosi döntés;
  PR ott, a WCAG AA-t a `tests/e2e/support/a11y.ts` mindkét témán ellenőrzi).

### M6.2 — Task-szint · Figma `138:18615` … `139:20343` (UI/UX 11.2, spec 23.2)

- **Cél:** típusok (milestone, approval), dátumtartomány, duplikálás, follow-up, emlékeztető,
  borítókép, `taskRef`, kontextusmenü, valódi linkek és tartomány-jelölés.
- **TESZT ELŐBB:** approval-döntés (jogosultság: csak a felelős; aktivitás-sor, Inbox-értesítés) ·
  „Convert to” + visszavonás · `start_on ≤ due_on` · `QuickAddParser` öt nyelvű tartomány-esetei ·
  duplikálás-opciók (melléklet nem másolódik bájtra) · emlékeztető-job időzónánként · borító csak
  `clean` képből · `taskRef`: korlátozott task nem szivárogtat címet / létezést, a szerveroldali
  `RichText` allowlist és a sanitizer · kontextusmenü tömeges kijelöléssel · Asana milestone / approval
  import, idempotens újrafutás.

### M6.3 — Nézetek és projekt-szint · Figma `139:19947`, `140:20912` … `141:21924` (UI/UX 11.3, spec 23.3)

- **Cél:** swimlane (N1), kártya-megjelenés (N2), projekt-státusz (N6), Workload (N8), Dashboard (N9).
- **TESZT ELŐBB:** sávok közötti húzás If-Match-csel · státuszjelentés + értesítés a követőknek ·
  Workload csak a látható taskokból, OOO-levonással · Dashboard-számok egyezése a listával · a Dashboard
  saját chunk, a `scripts/check-bundle.mjs` zöld · a11y mindkét témán.
- **Döntés (PLAN):** a grafikonok saját SVG-vel, a design-tokenekből; új, nem Venture-függőség
  tulajdonosi jóváhagyás nélkül nem jöhet.

### M6.4 — Idő · Figma `142:21718`, `142:22586` (UI/UX 11.4, spec 23.4)

- **Cél:** becslés, időbejegyzés, stopper, összesítés, CSV, fókuszmód + Pomodoro.
- **TESZT ELŐBB:** felhasználónként egyszerre egy futó stopper (a konfliktus nem árul el más
  workspace-beli taskot) · szerző szerkeszt / töröl (UndoToken), projekt-admin olvas · altask-összesítés ·
  CSV formula-védelem (mint az M5.6 S7) · `RoleMatrixTest` időbejegyzéssel · `F` billentyű,
  `prefers-reduced-motion` · importer Asana idő-mezők.

### M6.5 — Sablonok · Figma `143:22216`, `143:22557`, `143:22798` (UI/UX 11.5, spec 23.5)

- **Cél:** projekt mentése sablonként, task-sablon, workspace-szintű és saját sablonok.
- **TESZT ELŐBB:** a sablonba nem kerül felelős / komment / melléklet / idő · relatív dátumok · egyetlen
  tranzakciós Action, idempotencia-kulccsal, visszavonható · az onboarding-sablon ugyanezen az úton ·
  workspace-ek között nem visz át adatot · `RoleMatrixTest` (workspace-sablon: owner / admin).

### M6.6 — Együttműködés · Gate: venture-reviewer + venture-security · Figma `144:23287` … `145:24140` (UI/UX 11.6, spec 23.6)

- **Cél:** projekt-üzenetek (E1), doksik (E2), nyilvános űrlap (E3), proofing (E4).
- **TESZT ELŐBB:** privát projekt doksija / üzenete csak a jogosultnak · doksi-mentés If-Match + 409 +
  összevetés, verzió-előzmények (50) · űrlap: rate limit, honeypot, nem kitalálható és újragenerálható
  token, enumeráció- és tokenszivárgás-teszt, a beküldőnek nincs workspace-hozzáférése, a fájl a Files
  úton (presigned, scan) · pin csak `clean` képen, altaskká alakítás · nyers HTML sehol.
- **venture-security kötelező** (E3). Döntendő a PLAN-ben: a nyilvános token → workspace feloldása RLS alatt.

### M6.7 — Értesítések · Gate: venture-reviewer + venture-security · Figma `136:16693`, `146:25502` (UI/UX 11.7, spec 23.7)

- **Cél:** Web Push (E5), ventMail összefoglaló (I4).
- **TESZT ELŐBB:** a push payload nem tartalmaz task-tartalmat · feliratkozás eszközönként, kijelentkezéskor
  leiratkozás · a service worker adatos választ nem cache-el · „ne zavarj” + munkanapok időzónánként ·
  összefoglaló napi / heti, OOO alatt kimarad · `NullPush` driver, VAPID env-ben (HUMAN-QUEUE).

### M6.8 — Integrációk · Gate: venture-reviewer + venture-security · Figma `136:17085`, `146:24278`, `146:24601` (UI/UX 11.7, spec 23.8)

- **Cél:** ICS-feed (I1), e-mailből task (I2), Google Drive-link (G1).
- **TESZT ELŐBB:** ICS: csak a nekem kiosztott, általam látható taskok, token hash-elve, visszavonás /
  újragenerálás, enumeráció · I2: aláírás-ellenőrzött webhook, csak ellenőrzött feladócím, cc → követő,
  melléklet scan · G1: csak `drive.file`, token envelope-titkosítva és törlődik fióktörléskor, kikapcsolt
  workspace-ben sima link, tartalom nem töltődik le.
- **IMPLEMENTÁCIÓ:** `InboundMail` kontraktus + Null driver; `CloudDriveLinker` kontraktus (Null + Google,
  `GOOGLE_DRIVE_LIVE`).
- **Állj meg:** ha `drive` vagy `drive.readonly` scope kellene.

### M6.9 — Claude AI-asszisztens · Gate: venture-reviewer + venture-security · Figma `148:24987`, `148:25288`, `146:24278` (UI/UX 11.8, spec 23.9, ADR-0016)

- **Cél:** prompt → strukturált terv → előnézet → egy tranzakcióban alkalmazva, egy visszavonással.
- **TESZT ELŐBB:** Fake asszisztens rögzített tervekkel · jogosultság: nem szerkeszthető task kimarad, nem
  látható task neve nem szivárog · visszavonás (60 s) · keret-túllépés · kikapcsolt workspace · öt nyelv ·
  max. 50 változás · bármely hibánál teljes visszagörgetés · prompt-injection (a workspace tartalma adat)
  · tool-allowlist és argumentum-séma · a log tartalom nélkül.
- **Állj meg:** ha a közös Venture AI-réteg (Claude API-kulcs, modell, költségkeret) nem érhető el —
  Null driverrel kész, HUMAN-QUEUE.

### 12.9 M6 DoD

- [ ] M6.0–M6.9 kész; fázisvégi `venture-reviewer` a teljes ágra (+ `venture-security` ahol előírt)
- [ ] spec + UI/UX terv + fejlesztési terv + Figma-node-térkép frissítve (`/spec-sync`)
- [ ] Playwright öt nyelven, asztalin és mobilon, sötét és világos témán
- [ ] `TenantIsolation`, `ModuleBoundaries`, `RoleMatrix`, `I18nCoverage` zöld
- [ ] `HUMAN-QUEUE.md` új tételei dátummal (Google Cloud, VAPID, ventMail inbound + digest-sablon, ventSSO
      profil-API, venture-design világos téma, Claude API-kulcs és keret, ÁSZF/DPA AI-kiegészítés)
- [ ] `make check` zöld, tag `m6`; push + deploy

## 13. M7 — Nézetek, API és automatizáció, együttműködés, AI, doksik

**Cél:** a régi M6-backlog nagy részének megépítése: nézetek, nyilvános API és webhook, automatizáció,
közös szerkesztés, bővített AI, doksi-bővítések. A tulajdonos 2026-12-01-én hagyta jóvá („jóváhagyom ahogy
gondolod”). A teljes terv: `docs/plans/M7-terv.md` (≈ 65 munkanap), az állapot: `PHASE.md`, a spec: 24. fejezet,
a képernyők: UI/UX 11.10, a döntések: ADR-0019…0027.

**Munkamódszer:** csomagonként ág (`feat/m7.<n>-<név>`, az `origin/main`-ről), csomagonként „teszt előbb” →
kis lépések → `make check` → egy review-kör (`venture-reviewer`, más kontextus; `venture-security` ahol előírt;
a `venture-contract-guard` az API-ra és a gazda-szabályra) → merge a `main`-be, zöld CI-vel. A deploy csomagonként a
review után, az M7.15-ben a fázis záró review-ja. Éles rendszer: csak bővítő migráció, `*_LIVE` flag nem változik.
(Az M6 egyágas módszerétől eltér: 12. fejezet.)

**Minden csomagra:** a 12. fejezet „Minden csomagra” blokkja érvényes (pozitív / negatív út, több workspace,
404-szabály, vendég, privát projekt / task, `RoleMatrixTest`, öt nyelv, időzónák, If-Match, UndoToken, RLS +
`TenantIsolationTest`, nyilvános végpontok rate limitje és enumeráció-tesztje, WCAG-audit, saját chunk).
**TILOS (a fázisban):** a 12. fejezet listája, továbbá AI-hívás az M6.9-en és az M7.12-n kívül;
`*_LIVE` flag átbillentése; a `VENTTASK_CRDT` élesben bekapcsolása; `@venture/*` szerkesztése; saját megoldás
ott, ahol van gazda (az API-kulcs ventTask-kiadott, ADR-0020 — ez az egyetlen, dokumentált kivétel).

| Csomag | Tartalom | Gate | Figma | ADR | Állapot |
|---|---|---|---|---|---|
| M7.0 | Előfeltételek, ADR-köteg, Figma 21. sor | — | `167:26609` | 0019–0027 | Figma kész; az ADR-ek elfogadva |
| M7.1 | KEK-rotáció (`kid`, `secrets:rewrap`, `secrets:kek-status`) | reviewer + security | — | 0019 | kész |
| M7.2 | Doksi-bővítések: sablon, kép / melléklet, Legutóbbi | reviewer + security | `167:26654` | — | kész |
| M7.2a | Több felelős egy taskon | reviewer + security | `182:28544` | 0027 | kész |
| M7.3 | Mentett nézetek | reviewer + security | `167:26610` | — | kész |
| M7.4 | Táblázat nézet | reviewer | `167:26614` | — | kész |
| M7.5 | Timeline | reviewer | `167:26618` | — | kész |
| M7.6 | API-kulcsok, nyilvános `/v1`, új `Api` modul | reviewer + security + contract-guard | `167:26622` | 0020 | kész |
| M7.7 | Kimenő webhookok, SSRF-kliens, egress-izoláció | reviewer + security + contract-guard | `167:26626` | 0021 | kész |
| M7.8 | Automatizációk | reviewer + security | `167:26630` | 0022 | kész |
| M7.9 | Nyilvános board-link | reviewer + security | `167:26634` | 0023 | kész |
| M7.10 | CRDT-infra (Yjs a Reverb fölött), `VENTTASK_CRDT` mögött | reviewer + security | — | 0024 | kész |
| M7.11 | Közös leírás-szerkesztés a task-panelen | reviewer + security | `167:26638` | 0024 | kész; élesben ki |
| M7.12 | AI: altask-bontás és összefoglaló | reviewer + security + contract-guard | `167:26642` | 0025 | kész |
| M7.13 | Task másolása workspace-ek között | reviewer + security | `167:26646` | 0026 | kész |
| M7.14 | Claude-projekt link (csak link) | reviewer + security | `167:26650` | — | kész |
| M7.15 | Fázis-review, teljes e2e, spec-sync, deploy | reviewer + security + contract-guard | — | — | review, e2e és spec-sync kész (2026-12-03); a deploy a tag után |

**Állj meg és kérdezz:** a Figma-keret hiányában a felület nem készül (HUMAN-QUEUE, „Figma hiányzik: …”); új
függőség jóváhagyás nélkül nem kerül be (az M7-ben jóváhagyott: `yjs`, `y-protocols`, `@tiptap/extension-collaboration`,
`@tiptap/extension-collaboration-caret`, `@tiptap/y-tiptap`); az API-kulcs és az AI gazda-szabálya, ha a
contract-guard elutasítja.

### 13.1 M7 DoD

- [x] M7.0–M7.14 kész, minden elfogadási kritériumhoz zöld teszt
- [x] spec (7.5, 14, 15.1, 17, 21, 23, 24) + UI/UX terv (3, 11.10) + fejlesztési terv (13) + Figma node-térkép frissítve (`/spec-sync`)
- [x] fázisvégi `venture-reviewer` + `venture-security` (2026-12-03): a megállapítások javítva a #107-ben, a nyitott NIT-ek: `BACKLOG.md`, `HUMAN-QUEUE.md` H84
- [ ] `venture-contract-guard`: `/v1` csak bővül, gazda-szabály
- [x] Playwright öt nyelven, asztalon és mobilon, sötét és világos témán, WCAG-audittal: teljes futás 1711 teszt, zöld (a tömeges hibák környezetiek voltak)
- [ ] `make check` zöld (a tag előtt)
- [ ] `TenantIsolation`, `ModuleBoundaries`, `RoleMatrix`, `I18nCoverage`, `ProjectVisibilityWalker`, `GuestWalker`, `NoRawCrypto` zöld
- [ ] `docs/api/openapi.yaml` frissítve; nyilvános végpontok (`/b/*`, kulcsos API) rate limit- és enumeráció-tesztje zöld
- [ ] KEK-rotáció: KAT-vektorok, dry-run, runbook (`docs/runbooks/deploy.md`) — kész; az éles rotáció emberi lépés
- [ ] `HUMAN-QUEUE.md` új tételei dátummal (köztük: `CLAUDE_LIVE` előtti jogi átnézés, `WEBHOOKS_LIVE`, `VENTTASK_CRDT` bekapcsolása)
- [ ] nem destruktív migrációk; `*_LIVE` flag nem változik; tag `m7`; push + deploy

### 13.2 Backlog (az M7-ből kimaradt)

Trello- és monday-import · natív mobil push · ventVault-driver · ventSupport / ventOS / ventPost task-integráció ·
a doksik CRDT-s szerkesztése · „Webhook küldése” automatizáció-akció, cron-trigger, projektek közti szabály ·
ventSSO-tokenes `/v1`-hozzáférés és saját MCP-szerver. A v2 Vászon (Miro-szerű) csak gyűjtés: `BACKLOG.md`.

---

## 14. `HUMAN-QUEUE.md` — induló tételek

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
- [ ] `venture-reviewer` tiszta; `venture-security` (ha RLS / szerep / token)
- [ ] spec + UI/UX terv + Figma + ez a terv frissítve, ha a valóság elmozdult (`/spec-sync`)
- [ ] `main` zöld, a fázis tag-elve, `PHASE.md` a következő fázisra állítva
