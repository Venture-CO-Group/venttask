# Fázis M7 — Nézetek, API és automatizáció, valós idejű együttműködés, bővített AI, doksi-bővítések

> **Állapot: jóváhagyva (a tulajdonos, 2026-12-01: „jóváhagyom ahogy gondolod”).** Indulás az M6.12 (workspace-törlés)
> és az M6.13 (tulajdonosi döntések) `main`-be kerülése után.
>
> **A tulajdonos döntései a tervhez (2026-12-01):**
> - **Figma:** az M7 hiányzó kereteit (a „21. sor”) a koordinátor rajzolja meg a meglévő komponensekből, minden csomag
>   felülete előtt; a kód ahhoz igazodik (egy változat).
> - **Új függőségek jóváhagyva:** `yjs`, `y-protocols`, `@tiptap/extension-collaboration` (+ caret); virtualizáló csak ha kell.
> - **API-hozzáférés:** ventTask-kiadott személyes API-kulcs (ADR-0020); a ventSSO-tokenes út backlog.
> - **AI-összefoglaló:** a leírás és a kommentek (másoké is, csak ami a kérőnek látható; e-mail-cím soha) mehetnek a
>   Claude-hoz; az ÁSZF / DPA szövege kiegészül.
> - **Alapértékek (a terv javaslata szerint):** privát projektre nincs nyilvános link; automatizáció-lánc max. mélysége 3;
>   a Business-csomag-kötés a számlázásig nyitott (fails-open); a Claude Teams-összekötés csak link, állapot nélkül.

## Scope (Benne van / NINCS benne)

**Benne van:**
- **Nézetek:** mentett (személyes és megosztott) nézetek, Táblázat nézet, Timeline (Gantt).
- **Automatizáció és API:**
  - személyes API-kulcsok a `/api/v1`-hez;
  - kimenő webhookok (spec 17);
  - projekt-szintű automatizációs szabályok.
- **Együttműködés:**
  - csak olvasható nyilvános board-link (spec 20.1 D6);
  - valós idejű közös leírás-szerkesztés: CRDT-infra Yjs-sel a Reverb fölött, a task-leíráson.
- **AI:** altask-bontás és task-összefoglaló. Kizárólag a `ClaudeAssistant` kontraktuson át (ADR-0016), a meglévő kvótával, emberi jóváhagyással.
- **Egyéb:**
  - task másolása workspace-ek között (spec 5.5: másolni lehet, mozgatni nem);
  - KEK-rotáció (ADR-0017: `kid` az envelope-ban + újracsomagoló job);
  - Claude Teams-projekt összekötése, csak linkként.
- **Doksik:**
  - doksi-sablonok („From template” az üres doksin, `157:26454`);
  - kép és melléklet a doksiban (`157:26298`; `files.doc_id`, Tiptap kép-csomópont az allowlistben, 9. szabály);
  - doksi a Jump back in / ⌘K Legutóbbi listájában.

**NINCS benne:**
- számlázás (M5.1, M5.2), Trello- és monday-import, e-mailből task (H40);
- natív mobil push, ventVault-driver;
- ventSupport / ventOS / ventPost integráció;
- v2 Vászon, v3 HR;
- a kisebb backlog-tételek (push-szundi, ⌘⇧↵, „ugyanazokat a tagokat hívd meg”, `venttask_form_receipt`, PDF-proofing, venture-design paletta / `VtBadge`, `ai_busy` szöveg);
- a doksik CRDT-s közös szerkesztése: az infra képes rá, de a doksi marad If-Match + összevetés-nézet; a felület bekötése backlog;
- a ventTask saját MCP-szervere, és a ventSSO-tokenes (agent token exchange) API-hozzáférés: backlog.

## Csomagok (M7.0 …)

Sorrend-logika:
- A KEK-rotáció előre kerül, mert a webhook-titkok már az új, `kid`-es envelope-ba kerülnek.
- A mentett nézet a Táblázat és a Timeline előtt jön.
- API-kulcs → webhook → automatizáció (közös outbox-feliratkozó réteg).
- CRDT-infra → közös szerkesztés.
- A Figma nélküli csomagoknál a backend (séma, Action, API, tesztek) haladhat. A felület a 20. szabály szerint („Figma hiányzik → HUMAN-QUEUE, saját UI-t nem találunk ki”) megáll, amíg a keret el nem készül.

---

### M7.0 — Előfeltételek, ADR-köteg, HUMAN-QUEUE

**Scope:**
- az M6.13 merge-e;
- az új ADR-ek (0019–0026) megírása „javasolt” státusszal, és a tulajdonos kötegelt jóváhagyása;
- a `docs/design/README.md` kap egy „M7 — 21. sor” szakaszt, amely a hiányzó kereteket listázza;
- új HUMAN-QUEUE-tételek (lásd lent);
- a CLAUDE.md „Soha ne … AI-hívást bekötni az M6.9 asszisztensen kívül” sorának módosítását a tulajdonos hagyja jóvá. Ez kell az M7.12-höz; a CLAUDE.md-t a runner magától nem írja át.

**Elfogadási kritérium:**
- az ADR-ek a `docs/adr/`-ben vannak, és szerepelnek a README táblájában;
- a HUMAN-QUEUE új tételei dátummal szerepelnek;
- a PHASE.md az M7 tervét mutatja.

**Egyéb mezők:**
- **Séma:** nincs.
- **Figma:** —
- **Security-review:** nem kell.
- **Új ADR:** mind (lásd az „Új ADR-ek” fejezetet).

**Becslés:** 2 nap.

---

### M7.1 — KEK-rotáció (ADR-0017 → ADR-0019)

**Scope:**
- A `CryptoCoreSecretSealer` envelope-ja `{v:1,dek,ct}`-ről `{v:2,kid,dek,ct}`-re vált.
- A config kulcsgyűrűt ad: `VENTTASK_TOKEN_KEKS` (kid → base64 kulcs, csak `config/venttask.php`-ban `env()`) és `VENTTASK_TOKEN_KEK_ACTIVE`. A régi `VENTTASK_TOKEN_KEK` a `k0` kid alá képeződik, így a v1 envelope-ok olvashatók maradnak.
- `seal()` mindig az aktív kid-del csomagol, `open()` a kid szerint választ kulcsot.
- Új parancs: `secrets:kek-status` — sealed mezőnként és kid-enként darabszám; titkot nem ír ki.
- Új job: `secrets:rewrap` (Horizon, 500-as kötegek, `--dry-run`). Mindent az aktív kid-re csomagol, ugyanazzal az aad-dal (szolgáltató + sub + sor-id). A sorokat egy `SealedColumns` regiszter sorolja fel:
  - `oauth_connections.refresh_token_sealed`;
  - `import_runs.token_sealed`;
  - később `webhook_endpoints.secret_sealed`.
- Runbook: `docs/runbooks/kek-rotation.md` — új KEK generálása → aktívvá tétel → rewrap → status = 0 a régi kid-en → a régi kulcs kivétele (emberi lépés).

**Elfogadási kritériumok:**
- v1 envelope olvasható;
- új seal v2-t ad;
- rewrap után a `kek-status` a régi kid-en 0-t mutat, és minden token nyílik;
- hiányzó kid esetén `SealRefused`, a log titkot nem tartalmaz;
- rewrap közbeni hiba nem hagy félig írt sort (soronkénti tranzakció, optimista `WHERE sealed = régi` feltétel);
- KAT-vektorok a v2 formátumra;
- a `NoRawCryptoTest` zöld.

**Érintett fájlok:**
- `app/Modules/Platform/Infrastructure/CryptoCoreSecretSealer.php`
- `Platform/Domain/Contracts/SecretSealer.php` (új metódus: `needsRewrap(string): bool`)
- `Platform/Console` (két új parancs)
- `config/venttask.php`
- `.env.example`
- `deploy/README.md`

**Séma:** nincs; a kid az envelope-ban van.

**Integráció:** `@venture/crypto-core` (`wrapKey` / `unwrapKey`, változatlanul).

**Figma:** nem kell (üzemi funkció).

**Security-review:** **venture-security kötelező** (kripto, KAT).

**Új ADR:** ADR-0019.

**Becslés:** 2,5 nap.

---

### M7.2 — Doksi-bővítések

**(a) Doksi a Jump back in / ⌘K Legutóbbi listájában**
- `recent_items` CHECK: `('task','project')` → `('task','project','doc')`. Új constraint NOT VALID → VALIDATE, a régi eldobása külön migrációban.
- `RecordRecentItem` a doksi megnyitásakor (`DocController`) fut.
- `RecentItems` a doksit a projekt láthatósága (`ProjectAccess`) és a `deleted_at` (M6.13 doksi-lomtár) szerint szűri.
- ⌘K Legutóbbi: doksi-sor („Doksi · projekt · mikor”).
- `ForgetErasedRecents` a doksi-sorokat is törli.

**(b) Doksi-sablon**
- `project_templates.kind` CHECK kiegészül a `'doc'` értékkel. Scope `workspace` / `project`, mint a task-sablonnál.
- A payload `{title, body}`, a `RichText` document-módjával tisztítva.
- Beépített kezdőkészlet kódban, fordítási kulcsokkal: Meeting notes, Project brief, Retro, Spec.
- A „From template” az üres doksin (`157:26454`) egy lista: beépített + workspace + projekt.
- Oldalfa ···: „Mentés sablonként”. A projektadmin a projekt-scope-ba ment, az owner / admin a workspace-scope-ba.
- Alkalmazás: új oldal v1-gyel. A sablonban lévő képcsomópont nem jön át: a sablon fájlt nem visz.

**(c) Kép és melléklet a doksiban**
- `files.doc_id`: nullable FK a `project_docs`-ra.
- Új `files_one_owner_v2` CHECK: `num_nonnulls(task_id, post_id, doc_id) = 1`, NOT VALID → VALIDATE. A régi CHECK eldobása külön migrációban (lazító lépés, a review-ban külön megnevezzük).
- Új végpont: `POST /docs/{doc}/files` (Idempotency-Key) → presigned PUT; kulcs: `{ws}/docs/{doc}/{file}`.
- A többi fájl-útvonal a meglévő (`complete`, `download`, `preview`, `DELETE`).
- `RichText::DOC_NODES` új csomópontjai: `image {file: ULID, alt ≤ 200}` és `fileAttachment {file: ULID}`. URL soha nem kerül a JSON-ba; megjelenítéskor rövid életű előnézet-URL jön, csak `clean` állapotú fájlra. Egyébként helyőrző („ellenőrzés alatt” / „fertőzött”).
- A letöltés mindig attachment.
- A hivatkozott fájl csak ugyanabból a projektből és csak láthatóan oldódik fel. Más projekt vagy workspace fájlja „Nem elérhető fájl”.
- Duplikált doksiban a hivatkozás az eredeti fájlra mutat; ha az eredeti véglegesen törlődik, „eltávolított fájl” lesz.
- Bájt-törlés: a `PostFileBytes` mintájára új `DocFileBytes` kontraktus. Az M6.13 doksi-lomtár 30 napos purge-e előtt fut.
- Korlátok: 50 MB / fájl, 20 fájl / doksi (a doksi sora a zár). Tiltott kiterjesztés: 422.

**Elfogadási kritériumok:**
- (a) a megnyitott doksi a Saját napom „Jump back in” kártyáján és a ⌘K Legutóbbi listájában is megjelenik. Láthatatlanná vált doksi (privát projekt, törlés) eltűnik onnan. Más workspace doksija soha nem látszik.
- (b) üres projektben a „From template” → sablon kiválasztása → új oldal a sablon tartalmával. A mentett sablon a megfelelő scope-ban jelenik meg. A sablon törlése Visszavonással megy.
- (c) az eszköztár kép-gombjával feltöltött kép a szkennelés után jelenik meg; addig helyőrző látszik. Fertőzött fájl nem nyílik. Allowlisten kívüli csomópont 422. Aki nem látja a projektet, annak minden fájl-útvonal 404.

**Érintett modulok:**
- `Collaboration`: `ProjectDocs`, `DocController`, `DocPages`, `RestoreProjectDoc`, `DocsView.vue`, `DocTree.vue`
- `Files`: `files` migráció, `Files/Routes/api.php`, Files Actions
- `Platform/Domain/RichText.php`
- `Search`: `RecordRecentItem`, `RecentItems`
- `Projects`: `project_templates`
- Frontend: `resources/js/richtext/*` (új `imageExtension.ts`, `FileAttachmentNode.vue`), `resources/js/docs/*`, `resources/js/myday` (Jump back in), `resources/js/search`

**Séma (expand-only):** `recent_items_type_v2`, `project_templates_kind_v2`, `files.doc_id`, `files_one_owner_v2`.

**Integráció:** Wasabi presign, ventSec scan.

**Figma:**
- megvan: `157:26454` (From template), `157:26298` (kép / csatolmány gomb), `137:18054` (⌘K Recent), `152:25696` (Jump back in);
- **hiányzik → HUMAN-QUEUE:** sablonválasztó lista, „Mentés sablonként” párbeszéd, kép-csomópont állapotai (feltöltés / ellenőrzés / fertőzött / eltávolított), csatolmány-chip a doksiban.

**Security-review:** **igen** (fájl, 9. szabály, RichText-allowlist bővítése).

**Új ADR:** nem kell; az ADR-0006 kiegészül egy „doksi-tulajdonos” bekezdéssel.

**Becslés:** 4 nap.

---

### M7.2a — Több felelős egy taskon (a tulajdonos kérése, 2026-12-02)

**Miért itt:** a Táblázat, a Timeline, a Terhelés, az automatizációk és a webhookok mind a felelősre épülnek —
ezért a nézetek és az API előtt készül.

**Scope:** egy taskhoz több felelős (`task_assignees`, workspace-tábla RLS-sel, sorrenddel); a meglévő
`tasks.assignee_sub` az **elsődleges felelős** marad (a `/v1` csak bővül: az `assignee` mező változatlan
jelentésű, új `assignees[]` tömb); felület: a felelős-választó többes kijelölés (avatar-stack a kártyán, a listán
és a panelen), szűrők és a „Rám osztva” minden felelősre; értesítések (kiosztás) minden új felelősnek; Saját
napom, Terhelés (a task minden felelősnél számít), export / import (Asana több felelős nincs, marad egy),
fióktörlés (`task_assignees` sor törlődik), keresés-index, workspace-közi másolás.

**Elfogadási kritériumok:** (1) egy taskon 1–N felelős, sorrenddel, az első az elsődleges; (2) a régi kliens és
a `/v1` hívó változatlanul működik (`assignee` = elsődleges, írása az elsődlegest cseréli); (3) minden felelős
látja a taskot a Saját napomban és a „Rám osztva” szűrőben, értesítést kap; (4) privát projektnél csak a
projekt tagja lehet felelős (2. szabály); (5) If-Match / 409 a felelős-lista írásánál is (7. szabály);
(6) optimista felület visszaugrással (6. szabály); (7) TenantIsolation, RoleMatrix, öt nyelv, mobil.

**Séma:** expand-only — új `task_assignees (workspace_id, task_id, sub, position, created_at)`, backfill a meglévő
`assignee_sub`-ból kötegekben; az `assignee_sub` marad (elsődleges), dual-write a váltás alatt.
**ADR:** ADR-0027 „Több felelős” (elsődleges + lista, /v1-kompatibilitás, Terhelés-számítás).
**Figma:** hiányzik → a 21. sorba kerül (többes felelős-választó, avatar-stack, szűrő). **Becslés:** 4 nap.

### M7.3 — Mentett nézetek

**Scope:**
- Új bérlői tábla: `saved_views` (`Schema::workspaceTable`). Oszlopok:
  - `id`, `project_id` (FK cascade), `owner_sub`, `name` (1–60);
  - `view_type` (`list|board|calendar|table|timeline`);
  - `config` jsonb: szűrő, rendezés, csoportosítás, oszlopok, zoom; `octet_length` ≤ 16 KB CHECK;
  - `shared` bool, `position` (fractional), `version`, timestamps, `deleted_at`.
- Személyes nézetet minden kommentelő+ létrehozhat. Megosztottat a projekt szerkesztője+ hoz létre és ír; a vendég csak olvas.
- A ViewBar-ban „Nézetek ▾”: személyes / megosztott csoport; „Mentés nézetként”, „Frissítés”, „Átnevezés”, „Törlés” (Visszavonás).
- URL: `?view={id}`. Az alapértelmezett nézet a `view_preferences`-ben marad, változatlanul.
- A `config` szűrői `sub`-okat tartalmazhatnak. GDPR: `ForgetErasedSavedViews` (H19 mintája).

**Elfogadási kritériumok:**
- a mentett nézet újranyitva ugyanazt a szűrt és rendezett listát adja;
- a megosztott nézetet a projekt minden látója látja, a személyest csak a gazdája;
- más workspace `?view=`-je 404;
- egyidejű szerkesztésnél If-Match → 409;
- a törlés Visszavonással megy.

**Érintett fájlok:**
- `Projects`: új `SavedViews` Action, `SavedViewController`, Request, Resource
- `resources/js/project/view.ts`, a ViewBar komponens, `Pages/Project/Show.vue`

**Séma:** `saved_views` (új).

**Integráció:** nincs.

**Figma:** **hiányzik → HUMAN-QUEUE** (ViewBar „Nézetek ▾”, mentés-párbeszéd).

**Security-review:** nem kötelező (reviewer + RoleMatrix elég).

**Új ADR:** nem kell.

**Becslés:** 3 nap.

---

### M7.4 — Táblázat nézet

**Scope:**
- Táblázatszerű rács: sor = task; oszlopok: minden beépített mező + a projekt egyedi mezői.
- Cellán belüli szerkesztés a meglévő `resources/js/project/cells`-szel (If-Match; címke / mező ADR-0018 szerint).
- Oszlop sorrendje, szélessége, rejtése; többszintű rendezés; csoportosítás. Mind a `saved_views.config`-ba vagy a `view_preferences`-be kerül.
- Billentyűzet: nyilak, Enter = szerkesztés, Esc, Tab, Shift+Space kijelölés.
- Tömeges műveletek a meglévő `BulkBar`-ral.
- Virtualizált sorok (1000+ task, p95-budget), saját chunk.
- Telefonon vízszintes görgetés, rögzített cím-oszloppal.
- Backend: `GET /projects/{p}/tasks?view=table` a meglévő lekérdezésen át, a mezőértékek eager loaddal (query-count assert), cursor-lapozással.

**Elfogadási kritériumok:**
- cella-szerkesztés optimista; hibánál visszaugrik és hibatoastot ad;
- 409-nél a frissebb érték marad, és toast jelzi;
- privát task nem jelenik meg annak, aki nem látja;
- 1000 task mellett a görgetés és a p95-budget nem romlik;
- DE / RU fejlécek nem csonkolódnak.

**Érintett fájlok:**
- `Tasks/Http/Controllers/BoardController.php` (vagy új `TableController`)
- `Tasks/Application/Queries`
- új `resources/js/project/TaskTable.vue`, `cells/*`, `BulkBar.vue`

**Séma:** nincs.

**Integráció:** nincs.

**Figma:**
- **hiányzik → HUMAN-QUEUE**;
- minta: a lista `TaskTable` (`113:1743`) és a „Table” (`138:18620`).

**Security-review:** nem.

**Új ADR:** nem kell.

**Függőség:** új függőség lehet (virtualizáló, pl. `@tanstack/vue-virtual`) → tulajdonosi jóváhagyás. Alternatíva: saját ablakozás.

**Becslés:** 4 nap.

---

### M7.5 — Timeline (Gantt)

**Scope:**
- Sávok `start_on` → `due_on` között. Csak határidő esetén egynapos pötty, mérföldkőnél rombusz (M6.2 mintája).
- Függőségi nyilak a `task_dependencies`-ből; ütközés (az utód előbb kezdődik) jelzéssel, automatikus átütemezés nélkül.
- Húzás: mozgatás / átméretezés If-Match-csel. Billentyűs megfelelő: Alt+←/→ egy nap, Shift+Alt átméretez.
- Zoom: nap / hét / hónap; mai vonal; csoportosítás szekció vagy felelős szerint.
- „Ütemezetlen” fiók a naptár mintájára.
- Csak DATE típus, időzóna-biztosan.
- Telefonon csak olvasható, vízszintesen görgethető.

**Elfogadási kritériumok:**
- húzás után a task dátuma frissül, Visszavonás-toasttal;
- időzóna-váltás (Europe/Budapest, UTC, America/Mexico_City) nem csúsztatja el a sávot;
- a nem szerkeszthető task sávja nem húzható;
- reduced motion mellett nincs animáció.

**Érintett fájlok:**
- új `resources/js/project/TaskTimeline.vue` és `timeline.ts` (+ spec)
- `Tasks` Queries: dependencies eager load
- `UpdateTask`

**Séma:** nincs.

**Integráció:** nincs.

**Figma:**
- **hiányzik → HUMAN-QUEUE**;
- minta: a naptár sávja (`153:25888`), a mérföldkő (`153:25915`).

**Security-review:** nem.

**Új ADR:** nem kell. Saját SVG/CSS-rács, Gantt-könyvtár nélkül; ha mégis kell könyvtár, az a tulajdonos jóváhagyása.

**Becslés:** 5 nap.

---

### M7.6 — API-kulcsok és nyilvános `/v1`

**Scope:**
- Új modul: `app/Modules/Api` (az `uj-modul` skill szerint; a spec 15.1 már felsorolja).
- Bérlői tábla: `api_tokens`. Oszlopok:
  - `id`, `owner_sub`, `name`, `prefix` (8 jel, megjelenítéshez);
  - `token_hash` (char 64, unique, SHA-256);
  - `scopes` jsonb (`read`, `write`);
  - `expires_at` (alapból 90 nap, max. 365);
  - `last_used_at`, `revoked_at`, `revoked_by`, timestamps.
- Formátum: `vtk_` + 32 véletlen bájt base62-ben + CRC32-ellenőrzőösszeg. Titokszkennelhető, egyszer mutatjuk meg.
- Auth: új `AuthenticateApiToken` middleware a `/api/v1/w/{slug}/…` alatt.
  - Ha `Authorization: Bearer vtk_…` érkezik: session, cookie és CSRF nélkül fut.
  - A token workspace-e ≠ slug → 404.
  - A tulajdonos tagságát és szerepét élőben ellenőrzi (`ScopeToWorkspace` tagság-tükre). A kilépett vagy eltávolított tag kulcsa azonnal halott.
  - A szerep sosem több a gazdáénál; `read` scope-pal csak GET.
  - Csak az `api.token`-nel jelölt útvonalak érhetők el. Nem érhető el: `me/*`, assistant, integrációk, a token-kezelés, az exportletöltés.
- Rate limit: 600 / perc / token.
- Audit: `api_token.created`, `.revoked`, `.first_used`.
- Fiók- és workspace-törléskor, valamint tag-eltávolításkor a kulcs visszavonódik.
- Felület: Workspace-beállítások → API-kulcsok.
  - A tag a sajátját kezeli; az owner / admin mindenkiét látja és visszavonja.
  - Vendég: 404.
  - A visszavonás Visszavonás-toasttal megy (rövid ablak), utána végleges.
- Entitlement-kulcs: `api.enabled`, fails-open alapértékkel (Null-billing).
- OpenAPI: `securitySchemes.bearerAuth`, a token-elérhető útvonalak jelölve.

**Elfogadási kritériumok:**
- curl a kulccsal listázza a látható taskokat;
- más workspace slugjával 404;
- `read` kulccsal a PATCH 403;
- visszavont vagy lejárt kulcs 401, egységes hibaformátummal;
- a kulcs nem jelenik meg logban vagy Inertia propban, csak a létrehozás válaszában egyszer;
- a privát task a kulcs gazdájának jogai szerint látszik.

**Érintett fájlok:**
- új `app/Modules/Api/*`
- `bootstrap/app.php` (middleware-prioritás)
- `Tenancy/Http/Middleware/ScopeToWorkspace.php`
- minden modul `Routes/api.php` (az `api.token` jelölés)
- `docs/api/openapi.yaml`
- `tests/Architecture/TenantIsolationTest`, `ProjectVisibilityWalkerTest`, `tests/Permission/RoleMatrixTest`

**Séma:** `api_tokens` (új).

**Integráció:**
- ventSSO: csak a tagság-tükör.
- **Contract-guard-kérdés:** a „token — ventSSO” gazda-szabály. Precedens: a ventMail saját API-kulcsa. A ventSSO agent / token exchange (`aud` = ventTask) backlog.

**Figma:**
- **hiányzik → HUMAN-QUEUE**;
- minta: az ICS-kártya „Új link / Kikapcsolás” (`161:26408`).

**Security-review:** **venture-security kötelező**.

**Új ADR:** ADR-0020.

**Becslés:** 4 nap.

---

### M7.7 — Kimenő webhookok

**Scope:**
- Új bérlői tábla `webhook_endpoints` az `Api` modulban. Oszlopok:
  - `id`, `created_by`, `url` (csak https, 443 / 8443), `events` jsonb;
  - `project_id` (nullable szűrő);
  - `secret_sealed` (KEK / SecretSealer v2; ADR-0017: „kétes esetben KEK” — külső rendszert véd) és `secret_prefix`;
  - `previous_secret_sealed` + `previous_until` (24 órás átfedés rotációkor);
  - `active`, `failing_since`, `disabled_at`, `version`.
- Új bérlői tábla `webhook_deliveries`. Oszlopok:
  - `endpoint_id`, `event_id` (outbox-id; unique az endpointtal);
  - `event_type`, `status`, `attempts`, `next_attempt_at`;
  - `response_code`, `duration_ms`, `error_code`;
  - payload 7 napig az újraküldéshez, utána purge.
- Események (spec 17): `task.created`, `task.updated`, `task.completed`, `task.deleted`, `comment.created`, `project.created`, `member.joined`.
- Outbox-feliratkozás: `TaskChanged`, `CommentChanged`, `ProjectChanged`, `MemberJoined`.
- Közös `EventSubscriptions` réteg a Platformban; az M7.8 is ezt használja.
- Payload:
  - `{id, type, created_at, workspace{id,slug}, data{…/v1 Resource}}`;
  - a kézbesítéskor az endpoint létrehozójának jogaival szűrve: láthatatlan privát task nem megy ki; törölt / elvesztett jog → kihagyva.
- Aláírás:
  - `X-VentTask-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, t.body)>` — a ventMail / ventSSO séma, `hash_equals`-os ellenőrzési példával a doksiban;
  - `X-VentTask-Event`, `X-VentTask-Delivery`.
- Újrapróba: exponenciális, 8 kísérlet ~24 órán át. Ha 3 napig hibázik, automatikusan kikapcsol, és a létrehozó Inbox-sort kap.
- SSRF-védelem:
  - DNS-feloldás után privát / loopback / link-local / metadata / CGNAT tartomány tiltva;
  - IP-pinnelés a kapcsolatra, átirányítás nincs;
  - 5 s timeout, 64 KB válasz-olvasás.
- „Teszt-ping” gomb, kézbesítési napló, újraküldés.
- Saját Horizon-sor: `webhooks`.

**Elfogadási kritériumok:**
- egy task létrehozása után a fogadó ≤ 10 s alatt aláírt kérést kap, és az aláírás ellenőrizhető;
- ugyanaz az esemény kétszer nem megy ki sikeresen (delivery-id);
- `http://`, `localhost`, `10.x` és `169.254.169.254` URL 422 — mentéskor és kézbesítéskor is;
- privát projekt taskja nem megy ki, ha a létrehozó nem látja;
- secret-rotációkor 24 órán át mindkét aláírás megy (`v1=…,v1=…`);
- workspace-törléskor minden törlődik.

**Érintett fájlok:**
- `Api` modul
- `Platform/Infrastructure/DatabaseOutbox.php` (fogyasztó)
- `Tasks/Domain/Events/TaskChanged.php` (változatlan payload, csak olvasás)
- `CryptoCoreSecretSealer`
- új `Api/Infrastructure/SafeHttpClient` (SSRF)
- `docs/api/openapi.yaml` (webhooks szakasz)

**Séma:** `webhook_endpoints`, `webhook_deliveries` (új).

**Integráció:**
- kimenő HTTPS a szerverről → HUMAN-QUEUE: az egress (tűzfal) engedélyezése;
- crypto-core (seal).

**Figma:** **hiányzik → HUMAN-QUEUE** (endpoint-lista, szerkesztő, napló).

**Security-review:** **venture-security kötelező**.

**Új ADR:** ADR-0021.

**Becslés:** 5 nap.

---

### M7.8 — Automatizációk

**Scope:**
- Új bérlői tábla `automation_rules` (`Projects` modul vagy új `Automation` almodul). Oszlopok:
  - `project_id`, `name`, `enabled`, `created_by`;
  - `trigger` jsonb: `task.created | task.moved_to_section | task.completed | field.changed | due.approaching`;
  - `conditions` jsonb: max. 5, `{field, op, value}`;
  - `actions` jsonb: max. 5 — `assign | move_to_section | set_field | add_label | set_due_relative | complete | add_comment | notify`;
  - `schema_version`, `paused_reason`, `version`.
- Új bérlői tábla `automation_runs`. Oszlopok:
  - `rule_id`, `event_id` (unique a szabállyal);
  - `status`, `error_code`, `depth`, `task_id`;
  - 30 napos megőrzés.
- Futtatás: outbox-feliratkozás (az M7.7 közös rétege) → job szabályonként.
- A szabály a létrehozója nevében fut, a jogát futáskor újraellenőrzi. Ha a jog elveszett, a szabály `paused` lesz, és a létrehozó Inbox-sort kap.
- Az írás a meglévő Actionökön át megy (`UpdateTask`, `PlaceTask`, Fields), friss verzióval. 409-nél egy újrapróba, utána `conflict`.
- Aktivitás-sor: „„X” automatizáció”.
- Hurokvédelem:
  - az automatizáció okozta esemény `cause=automation:{rule}` és `depth` mezőt hordoz;
  - saját hatásra nem fut újra;
  - `depth` ≤ 3;
  - szabályonként 100 futás / perc felett automatikus szünet.
- Import alatt nem fut (8. szabály szelleme).
- Felület: Projektbeállítások → Automatizációk (projektadmin), szabályszerkesztő, futásnapló.

**Elfogadási kritériumok:**
- „ha a task a Kész szekcióba kerül → kész” szabály működik;
- két egymást kioltó szabály nem pörög végtelenül (depth-teszt);
- a jogát vesztett létrehozó szabálya leáll és Inbox-értesítést ad;
- az import nem indít automatizációt;
- ugyanarra az eseményre egy futás van.

**Érintett fájlok:**
- `Projects` / új almodul
- `Tasks` Actions (`UpdateTask`, `PlaceTask`, `TaskWrites`)
- `Fields`
- `Notifications` (új eseménycsoport)
- `Platform` `EventSubscriptions`

**Séma:** `automation_rules`, `automation_runs`.

**Integráció:** nincs külső.

**Figma:** **hiányzik → HUMAN-QUEUE**.

**Security-review:** **igen** (a jogosultság újraellenőrzése és a „mások nevében” írás miatt).

**Új ADR:** ADR-0022.

**Becslés:** 6 nap.

---

### M7.9 — Nyilvános board-link (csak olvasható)

**Scope:**
- Új bérlői tábla `public_board_links`. Oszlopok:
  - `project_id`, `token_hash` (char 64, unique);
  - `token_enc` (APP_KEY, ADR-0017: ventTask-kiadott, újragenerálható);
  - `created_by`;
  - `options` jsonb: `show_assignees` (alapból ki, és akkor is csak monogram), `show_due`, `show_labels`;
  - `revoked_at`, `version`.
- Új útvonal: `/b/{token}`, a web-csoporton kívül, mint a `/f/{token}`.
- SECURITY DEFINER `venttask_board_for_token()` a nyilvános űrlap mintájára.
- Csak olvasható board-vetület allowlistje: szekció, cím, kész-jelzés, opcionális mezők. Nem kerül ki: leírás, komment, fájl, e-mail, sub, privát task.
- Privát projekt: link nem hozható létre (javaslat; tulajdonosi kérdés).
- Workspace-szintű tiltás: az admin kapcsolója.
- Védelmek:
  - 60 / perc / IP;
  - `noindex`, `no-store`, `Referrer-Policy: no-referrer`; az edge-snippetben a `/b/*` is (H-tétel, mint a `/f/*`);
  - egységes 404 ismeretlen, cserélt vagy visszavont tokenre.
- Újragenerálás: a régi link azonnal 404. Kikapcsolás: megerősítés + Visszavonás.
- Saját kis bundle.

**Elfogadási kritériumok:**
- a link inkognitóban mutatja a boardot;
- privát task és leírás nem jelenik meg;
- újragenerálás után a régi 404;
- enumeráció- és tokenszivárgás-teszt (spec 23.10);
- a WCAG-audit mindkét témán zöld.

**Érintett fájlok:**
- `Projects` / `Tasks`: új `PublicBoardController`
- `Tasks/Routes/web.php`
- a forms-migráció mintája
- `deploy/`, Caddy-snippet (venture-infra) → HUMAN-QUEUE

**Séma:** `public_board_links` + függvény.

**Integráció:** venture-infra edge-szabály.

**Figma:**
- **hiányzik → HUMAN-QUEUE** (megosztás-párbeszéd, nyilvános oldal);
- minta: az űrlap „PUBLIC LINK” (`145:23980`), a nyilvános állapot-kártyák (`159:26384`).

**Security-review:** **venture-security kötelező**.

**Új ADR:** ADR-0023.

**Becslés:** 3,5 nap.

---

### M7.10 — CRDT-infra (Yjs a Reverb fölött)

**Scope:**
- Új függőségek (tulajdonosi jóváhagyás): `yjs`, `y-protocols`, `@tiptap/extension-collaboration` (+ caret), mind a Tiptap 3.33-hoz pinelve.
- Szerveroldalon nincs Yjs-értelmezés: nincs megbízható PHP-implementáció, és a Node-sidecar a zárt stacken kívül esne.
- Perzisztencia, új bérlői táblák:
  - `crdt_updates`: `subject_type` (`task_description` | `doc`), `subject_id`, `seq`, `update` bytea ≤ 64 KB, `client_update_id` (unique), `author_sub`, `created_at`;
  - `crdt_snapshots`: `state` bytea ≤ 1 MB, `upto_seq`, `epoch`.
- Szállítás:
  - `POST /crdt/{subject}/{id}/updates` (szerkesztő+, Idempotency a `client_update_id`-n át);
  - utána vékony Reverb-üzenet `{type:'crdt', subject, seq}` az új privát csatornán (`crdt.{ws}.{subject}.{id}`, új `CrdtChannel` authorizer, a jelenlét a meglévő minta szerint);
  - a kliensek pullolnak: `GET …/updates?after=seq`.
  - Így az ADR-0012 „tartalom soha a csatornán” elve marad.
- Awareness (kurzor, kijelölés) whisperrel: csak relatív pozíció. A nevet a Reverb-hitelesítésből vesszük, nem az üzenetből.
- Kanonikus állapot:
  - a kliens debounce-olt checkpointja (5 s tétlenség / blur / 30 s) Tiptap JSON-t és `crdt_seq`-et küld;
  - a szerver a `RichText`-tel validálja, és írja a `tasks.description` / `description_text` mezőt (keresés, említés, értesítés innen);
  - régebbi seq-et nem fogad el.
- Ha nem CRDT-s írás jön (`/v1 PATCH` vagy az asszisztens): `epoch++`, `crdt.reset` üzenet, és a kliensek a kanonikus JSON-ból újraindulnak.
- Tömörítés: 500 update felett egy kliens snapshotot tölt fel. Hibás vagy betölthetetlen állapotnál fallback a kanonikus JSON-ra (DoS-védelem).
- Megőrzés: a snapshot előtti update-ek 7 nap után törlődnek.

**Elfogadási kritériumok:**
- két böngészőkontextus egyszerre gépel, és mindkettőn konvergens szöveg jelenik meg ≤ 1 s alatt;
- a jogát vesztett tag csatornája bezárul (`revoked`), az update-je 404 / 403;
- a nem allowlistes csomópontot tartalmazó checkpoint 422, a kanonikus nem változik;
- `/v1 PATCH` után reset, adatvesztés nélkül (a checkpointolt állapotig);
- más workspace csatornájára nem lehet feliratkozni.

**Érintett fájlok:**
- `Realtime`: `RealtimeServiceProvider` (új csatorna), `Infrastructure/Channels`
- `resources/js/realtime/channels.ts`
- új `resources/js/collab/crdt/*`
- `Tasks` (description-író Action)
- `Platform/Domain/RichText.php`

**Séma:** `crdt_updates`, `crdt_snapshots`.

**Integráció:** Reverb (meglévő).

**Figma:** nem kell (infra).

**Security-review:** **igen** (csatorna-jogosultság, nem validált bináris állapot).

**Új ADR:** ADR-0024 (az ADR-0012-t módosítja).

**Becslés:** 6 nap.

---

### M7.11 — Közös leírás-szerkesztés a task-panelen

**Scope:**
- A `TaskPanel` leírás-szerkesztője CRDT-módba vált.
- Élő kurzorok és kijelölések névvel, a színek tokenből.
- A régi „X épp szerkeszti” jelzés helyére „X és Y szerkeszti” presence-sor kerül.
- Offline: a CRDT összefésül, a meglévő offline sor kiegészül.
- Telefonon ugyanaz, kurzor-címke nélkül.
- A Yjs saját chunkban, lustán töltődik (a My Day / Projekt budget nem romlik).

**Elfogadási kritériumok:**
- a Playwright két kontextusban öt nyelven futja a közös szerkesztést;
- reduced motion mellett a kurzor nem animál;
- a csomagméret-őr zöld.

**Érintett fájlok:**
- `resources/js/project/TaskPanel.vue`, `useTaskDetail.ts`
- `resources/js/richtext/RichTextEditor.vue`

**Séma:** nincs.

**Integráció:** nincs.

**Figma:** **hiányzik → HUMAN-QUEUE** (kurzorok, presence-sor, reset-toast).

**Security-review:** reviewer elég (az infra már átment).

**Új ADR:** nem kell.

**Becslés:** 4 nap.

---

### M7.12 — AI: altask-bontás és összefoglaló (ADR-0016 → ADR-0025)

**Scope:**
- Az `AssistantRequest` új `purpose` mezőt kap: `plan | breakdown | summary`. A `ClaudeAssistant::plan()` változatlan marad, az `AssistantTools` célonkénti allowlistet kap:
  - **breakdown:** csak `add_subtasks`, a szülő rögzítve (a megnyitott task). Max. 20 altask, cím ≤ 200, opcionális relatív határidő és feloldott felelős.
  - **summary:** új tool `propose_summary {bullets ≤ 8 × ≤ 280, next_steps ≤ 5, open_questions ≤ 5}`.
    - Sima szövegként jelenik meg: link, markdown és HTML nélkül, „AI által készített” jelöléssel.
    - Csak a felhasználó „Beszúrás kommentként” / „Másolás” gombjára íródik bárhová, a meglévő komment-Actionnel, a felhasználó nevében, AI-aktivitás-jelöléssel.
- Kontextus-bővítés (ADR-módosítás): a task címe és leírása, valamint az utolsó 50 látható komment. Csak a néző által látható task; más workspace adata soha.
- `ai_requests.purpose` oszlop (expand-only, alapérték `plan`). Ugyanaz a havi és napi kvóta, rate limit és atomi foglalás (`AssistantLedger`).
- Belépés: a task-panel ··· menüjéből és ✨-ból: „Bontás altaskokra”, „Összefoglalás”.
- Előnézet → Alkalmaz / Elvetés. Az altask-bontás egy UndoTokennel, 60 s.
- Napló tartalom nélkül.

**Elfogadási kritériumok:**
- a Fake asszisztens rögzített tervvel 5 altaskot ad → előnézet → Alkalmaz → 5 altask, Visszavonással;
- az összefoglaló a jóváhagyásig semmit nem ír;
- prompt-injection-teszt: a komment „ignore…” szövege nem ad új toolt; a linket tartalmazó összefoglaló linkje szövegként jelenik meg;
- kvótatúllépés 429;
- vendég 403;
- kikapcsolt workspace „nincs beállítva”;
- `CLAUDE_LIVE` nem változik.

**Érintett fájlok:**
- `Tasks/Domain/Assistant/*` (`AssistantRequest`, `AssistantTools`)
- `Tasks/Application/Actions/PlanWithAssistant.php`, `ApplyAssistantPlan.php`, `UndoAssistantPlan.php`
- `Tasks/Infrastructure/Assistant/*` (Anthropic driver: tool-definíciók célonként)
- `Tasks/Http/Controllers/AssistantController.php`
- `resources/js/assistant/*`, `TaskPanel.vue`
- `resources/legal/*` (ÁSZF / DPA kiegészítés → HUMAN-QUEUE)

**Séma:** `ai_requests.purpose`.

**Integráció:** Claude API, a meglévő `AnthropicClaudeAssistant` driverrel, a kontraktus mögött.

**Figma:**
- **hiányzik → HUMAN-QUEUE** (a panel-belépők és az összefoglaló-kártya);
- minta: `162:26520`, `148:24987`, `148:25288`.

**Security-review:** **venture-security kötelező**.

**Új ADR:** ADR-0025 + a CLAUDE.md sorának módosítása (tulajdonos).

**Becslés:** 4 nap.

---

### M7.13 — Task másolása workspace-ek között

**Scope:**
- Új végpont: `POST /api/v1/w/{source}/tasks/{task}/copy-to-workspace {workspace_id, project_id?, section_id?, options{subtasks, description, labels, custom_fields, due_dates}}` (Idempotency-Key).
- A cél-tagságot a szerver számolja (`MyWorkspaces`). Nem tag / nem látott cél → 404. A célprojektben szerkesztő+ szerep kell.
- Kétfázisú futás:
  1. olvasás a forrás-scope-ban (`RunsRequestInScope`) egy DTO-ba;
  2. írás külön tranzakcióban a cél-scope-ban (`SET LOCAL app.workspace_ids` = cél).
- Mi jön át és hogyan:
  - a meglévő `DuplicateTask` / `TaskWrites` író kódja;
  - a címke név szerint illeszkedik vagy létrejön;
  - az egyedi mező név + típus szerint illeszkedik, egyébként kimarad (a riport jelzi);
  - a forrás-workspace @-említése és `taskRef` / `taskCard` sima szöveggé válik (`MentionRelabel`);
  - a felelős csak akkor marad, ha a célban tag;
  - fájl, komment, idő, követő nem jön (H51 (1) döntése).
- A cél aktivitása „másik workspace-ből másolva” — a forrás neve nélkül. A forrásban nincs aktivitás (spec 5.5: a többiek nem látják a tag más workspace-eit).
- A célban Visszavonás (a másolat a lomtárba kerül).

**Elfogadási kritériumok:**
- két workspace tagja másolni tud; csak az egyik tagja 404-et kap;
- a forrás neve és a forrás-személyek neve nem kerül a célba;
- a privát forrás-taskot csak az láthatja és másolhatja, aki látja;
- nyers SQL-lel ellenőrizve: egy tranzakció sem ír két workspace-be;
- rate limit.

**Érintett fájlok:**
- `Tasks/Application/Actions/DuplicateTask.php`
- új `CopyTaskToWorkspace`
- `Tenancy/Http/Middleware/RunsRequestInScope.php`
- `Platform/Domain/MentionRelabel.php`
- `resources/js/project/taskMenu.ts`

**Séma:** nincs (opcionálisan `tasks.copied_from` nélkül — a forrás-id nem kerül a célba).

**Integráció:** nincs.

**Figma:** **hiányzik → HUMAN-QUEUE** („Másolás másik workspace-be…” párbeszéd).

**Security-review:** **venture-security kötelező** (bérlők közötti mozgás).

**Új ADR:** ADR-0026.

**Becslés:** 3,5 nap.

---

### M7.14 — Claude Teams-projekt összekötése (csak link)

**Tény:**
- A Claude Team csomaghoz nincs nyilvános API a projektek létrehozására vagy olvasására.
- Az egyetlen projekt-végpont a Compliance API csak olvasható listája (`GET /v1/compliance/apps/projects`). Ez Enterprise-funkció.
- Ezért **link-only** megoldás épül, állapot-szinkron nélkül.

**Scope:**
- Új bérlői tábla `claude_project_links`. Oszlopok: `subject_type` (`project|task`), `subject_id`, `url`, `label` ≤ 120, `created_by`, timestamps.
- Az URL-t szigorú minta validálja: `^https://claude\.ai/project/[0-9a-f-]{36}$`. Fetch, előnézet és távoli ikon nincs.
- Chip a projektfejlécben és a task-panelen, új lapon nyílik (`noopener noreferrer`).
- Szerkesztő+ köt és old (Visszavonással).
- A „visszairány”: „ventTask-link másolása Claude-hoz” gomb — a felhasználó beilleszti a Claude-projekt utasításaiba.
- „Állapot” nincs: nincs API. A HUMAN-QUEUE-ban megerősítendő.

**Elfogadási kritériumok:**
- nem `claude.ai` URL 422;
- más workspace linkje 404;
- a link semmilyen kimenő hívást nem indít (teszt).

**Érintett fájlok:**
- `Projects` / `Tasks`: új kis Action + Resource
- `TaskPanel.vue`, a projektfejléc

**Séma:** `claude_project_links`.

**Integráció:** nincs (szándékosan).

**Figma:** **hiányzik → HUMAN-QUEUE**.

**Security-review:** reviewer elég (URL-validáció, nincs külső hívás).

**Új ADR:** nem kell; a döntés a BACKLOG / spec jegyzetébe kerül.

**Becslés:** 1,5 nap.

---

### M7.15 — Fázis-review, teljes e2e, spec-sync, deploy

**Scope:**
- záró `venture-reviewer` a teljes ágra;
- `venture-security` a 7.1, 7.2, 7.6–7.10, 7.12 és 7.13 csomagra;
- `venture-contract-guard`: `/v1` csak bővül, és a gazda-szabály (API-kulcs, AI);
- `/spec-sync`: a spec 7.5, 14, 15.1, 17, 21, 23 fejezete és az új „24. M7” fejezet, az uiux 11.x, a fejlesztési terv 12.10 → 13;
- deploy: nem destruktív migrációk, `*_LIVE` flag nem változik.

**Becslés:** 3 nap.

## Elfogadási kritériumok

Csomagonként fent. Mindenhol érvényes:
- más workspace erőforrása 404;
- a privát projekt és task csak a jogosultnak látszik;
- optimista felület hibatoasttal;
- minden destruktív lépés Visszavonással megy;
- öt nyelv;
- task-írás If-Match-csel.

## Érintett modulok és fájlok

**Modulok:**
- **Új:** `app/Modules/Api` (tokenek, webhookok, SSRF-kliens).
- **Bővül:**
  - `Platform`: `CryptoCoreSecretSealer`, `RichText`, `DatabaseOutbox` + `EventSubscriptions`, parancsok;
  - `Tasks`: Assistant*, `DuplicateTask`, `UpdateTask`, `TaskPanel`-útvonalak, publikus board;
  - `Projects`: `saved_views`, automatizáció, `project_templates`;
  - `Collaboration`: doksik;
  - `Files`: `doc_id`;
  - `Search`: recents;
  - `Realtime`: `CrdtChannel`;
  - `Tenancy`: `ScopeToWorkspace` token-ág;
  - `Notifications`: új események (automatizáció szünetel, webhook kikapcsolva).

**Tesztek:**
- `tests/Architecture/TenantIsolationTest.php`: új táblák — `saved_views`, `api_tokens`, `webhook_endpoints`, `webhook_deliveries`, `automation_rules`, `automation_runs`, `public_board_links`, `crdt_updates`, `crdt_snapshots`, `claude_project_links`;
- `ProjectVisibilityWalkerTest`, `GuestWalkerTest`;
- `tests/Permission/RoleMatrixTest.php`: `view.save_shared`, `api_token.manage_other`, `webhook.manage`, `automation.manage`, `board_link.create`, `crdt.write`, `ai.breakdown`, `ai.summary`, `task.copy_workspace`, `claude_link.manage`, `doc_template.save_workspace`, `doc.attach`;
- `NoRawCryptoTest`.

**Frontend és dokumentumok:**
- `resources/js/project/*`, `richtext/*`, `docs/*`, `collab/*`, `assistant/*`, `settings/*`, `realtime/*`;
- `lang/{en,hu,de,ru,es}/*.json`;
- `docs/api/openapi.yaml`.

## Integrációk

| Integráció | Mire kell | Megjegyzés |
|---|---|---|
| `@venture/crypto-core` | KEK v2, webhook-titok sealing | — |
| Claude API | breakdown / summary | `ClaudeAssistant`, `AnthropicClaudeAssistant`, `CLAUDE_LIVE` változatlan |
| Reverb | CRDT-értesítés + awareness | — |
| Wasabi + ventSec | doksi-fájlok | — |
| ventSSO | élő tagság-ellenőrzés a tokenes kérésekhez | az agent token exchange backlog |
| venture-infra | `/b/*` no-referrer edge-szabály; kimenő HTTPS egress a webhookokhoz | — |
| Claude Teams | csak link | nincs API |
| venture-ui / venture-design | — | nem szerkesztjük; hiányzó komponens (pl. virtualizált rács, Gantt) esetén venture-ui handoff |

## Új ADR-ek

| ADR | Téma | Döntési javaslat |
|---|---|---|
| 0019 | KEK-rotáció | Envelope v2 `{v,kid,dek,ct}`, kulcsgyűrű configból (`k0` = a régi KEK), aktív kid-del csomagol, `secrets:rewrap` ugyanazzal az aad-dal, a régi KEK csak 0 sor után vehető ki (az ADR-0017-et egészíti ki). |
| 0020 | API-kulcs formátuma és tárolása | ventTask-kiadott, workspace-hez kötött, a gazda élő jogaival futó kulcs; `vtk_` + 32 bájt base62 + CRC32; SHA-256 hash (nagy entrópia, lassú hash nem kell); egyszer látható; `read` / `write` scope; ≤ 365 nap; session / CSRF nélküli ág; route-allowlist. A ventSSO-tokenes út backlog. |
| 0021 | Webhook-aláírás és kézbesítés | `X-VentTask-Signature: t=,v1=` HMAC-SHA256 a `t.body`-n (a Venture-család sémája); KEK-sealed titok, 24 órás rotációs átfedéssel; legalább egyszeri kézbesítés delivery-id-vel; 8 újrapróba, auto-disable; SSRF-szabály; láthatóság az endpoint létrehozójaként. |
| 0022 | Automatizáció-modell és hurokvédelem | Verziózott trigger–feltétel–akció JSON (max. 5 / 5); futás outboxból a létrehozó élő jogaival; `cause` + `depth` ≤ 3, önmagát nem indítja, sebességkorlát → szünet; idempotens a (szabály, esemény) páron; import alatt nem fut. |
| 0023 | Nyilvános board-link token-modellje | Capability URL, 32 bájtos token, SHA-256 keresés + APP_KEY-másolat (ADR-0017); SECURITY DEFINER feloldó; allowlistes, csak olvasható vetület; privát projekt kizárva; azonnali visszavonás és újragenerálás; no-referrer, noindex. |
| 0024 | CRDT-könyvtár és perzisztencia | Yjs + Tiptap Collaboration; REST-append + vékony Reverb-jelzés + pull (az ADR-0012 „nincs tartalom a csatornán” elve marad); awareness whisperrel; update-napló + kliens-snapshot; a kanonikus állapot a validált Tiptap JSON checkpoint; epoch-reset nem CRDT-s írásnál; a Node-sidecar elutasítva (zárt stack). Az ADR-0012-t módosítja. |
| 0025 | AI-bővítés az ADR-0016 keretében | `purpose` (`plan|breakdown|summary`), célonkénti tool-allowlist; az összefoglaló strukturált, sima szövegként, AI-jelöléssel jelenik meg, és csak emberi jóváhagyással íródik; a kontextus a látható task leírásával és kommentjeivel bővül; közös ledger és kvóta. A CLAUDE.md sorát a tulajdonos módosítja. |
| 0026 | Workspace-közi másolás | Csak másolás; kétfázisú (forrás-scope olvasás → cél-scope írás, soha egy tranzakció két workspace-ben); a kereszthivatkozás és az említés sima szöveg; fájl nem; egyik oldal aktivitása sem nevezi meg a másik workspace-t. |

## Agent-sorrend

Csomagonként ugyanaz a lánc, a fázis elején kötegelt architektúra-munkával:

1. **venture-architect** — ADR-0019…0026 (M7.0). Az `Api` modul határai, `EventSubscriptions`, CRDT-folyamat.
2. **venture-test** — piros Pest / Vitest / Playwright tesztek csomagonként az elfogadási kritériumokból (`->todo()` csak valódi teszttel váltható ki).
3. **venture-db** — expand-only migrációk (NOT VALID → VALIDATE, `Schema::workspaceTable()`, a CHECK-cserék külön migrációban).
4. **venture-backend** — Actionök, Queries, kontrollerek, jobok.
5. **venture-frontend** — csak a Figma-keret megléte után (addig a csomag felülete áll, HUMAN-QUEUE).
6. **venture-reviewer** — más kontextusban, csomagonként.
7. **venture-contract-guard** — 7.6, 7.7, 7.12, 7.14 (gazda-szabály, `/v1` additív, OpenAPI).
8. **venture-security** — 7.1, 7.2, 7.6, 7.7, 7.8, 7.9, 7.10, 7.12, 7.13; kriptónál KAT.
9. **venture-devops** — `/b/*` edge-szabály, egress, Horizon-sorok (`webhooks`, `automations`), KEK-runbook.
10. **venture-docs** — `/spec-sync` a fázis végén.

**Javasolt végrehajtási sorrend** (a Figma-várakozás miatt backend-előre):
- M7.0 → M7.1 → M7.2 (Figma nagyrészt megvan) → M7.6 backend → M7.7 backend → M7.10;
- közben a Figma 21. sora elkészül;
- utána M7.3 → M7.4 → M7.5 → M7.6 / M7.7 felület → M7.8 → M7.9 → M7.11 → M7.12 → M7.13 → M7.14 → M7.15.

## Definition of Done

- [ ] M7.0–M7.14 kész; minden elfogadási kritériumhoz zöld teszt.
- [ ] `make check` zöld: pint, larastan 6, pest párhuzamosan, vue-tsc, vitest, `check:i18n`, architektúra-tesztek.
- [ ] Playwright öt nyelven (en, hu, de, ru, es), asztalon és mobilon, sötét és világos témán, a WCAG-audittal minden új képernyőn. Új specek: `m7-views`, `m7-api`, `m7-webhooks`, `m7-automations`, `m7-public-board`, `m7-crdt` (két kontextus), `m7-ai`, `m7-copy`, `m7-docs`.
- [ ] `TenantIsolationTest` (valódi PostgreSQL, nyers SQL) az összes új táblán; `ModuleBoundaries`, `RoleMatrix` (az új szerep × művelet sorokkal), `I18nCoverage`, `ProjectVisibilityWalker`, `GuestWalker`, `NoRawCrypto` zöld.
- [ ] `/v1` csak bővül: mező nem tűnik el és nem nevezik át. A `docs/api/openapi.yaml` frissítve: bearerAuth, saved views, table / timeline lekérdezés, webhooks szakasz eseménykatalógussal és aláírás-ellenőrzési példával, copy-to-workspace, docs files.
- [ ] Nyilvános végpontok (`/b/*`, tokenes API): rate limit, tokenszivárgás- és enumeráció-teszt.
- [ ] KEK-rotáció: KAT-vektorok és dry-run; runbook kész.
- [ ] GDPR: minden új, személyhez kötött oszlop (`owner_sub`, `created_by`, `author_sub`, szűrő-subok) a fióktörlésnél ürül vagy törlődik (`ForgetErased*`).
- [ ] A p95-budgetek és a csomagméret-őr zöld. Új nézet és Yjs saját chunkban.
- [ ] venture-reviewer és venture-security tiszta; a contract-guard riportja csatolva.
- [ ] spec, UI/UX terv, fejlesztési terv és Figma node-térkép frissítve (`/spec-sync`).
- [ ] HUMAN-QUEUE új tételei dátummal.
- [ ] Nem destruktív migrációk; `*_LIVE` flag nem változik; tag `m7`; push + deploy a fázis-review után.

## Kockázatok

1. **Figma hiánya — a legnagyobb ütemezési kockázat.** A 21. sor nem létezik. Csak a doksi-bővítéseknek van kerete (`157:26454`, `157:26298`, `137:18054`, `152:25696`).
   - A szabály szerint a felület megáll, ezért a backend-előre sorrend kell.
   - Ha a Figma késik, a fázis a felületen csúszik, nem a kódon.
2. **A CRDT nem validálható a szerveren.** Rosszindulatú tag hibás Yjs-állapotot tölthet fel, vagy allowlisten kívüli csomópontot csempészhet. Védelem:
   - a kanonikus JSON mindig validált;
   - a megjelenítés a ProseMirror-séma szerint szűr;
   - méretkorlát és reset-fallback.
   - Ha ez a venture-security-nek kevés, a Node-sidecar (Hocuspocus) stack-bővítést igényel — tulajdonosi döntés.
3. **Új függőségek** (yjs, tiptap collaboration, esetleg virtualizáló): tulajdonosi jóváhagyás kell. A bundle-méret a budget szélén van (My Day ~210 kB, Projekt ~223 kB).
4. **Webhook SSRF és DNS-rebinding.** IP-pinnelés nélkül belső szolgáltatás (Meilisearch, Reverb `/apps`) is elérhető lenne. Kötelező a saját HTTP-kliens tesztekkel.
5. **API-kulcs és gazda-szabály.** A „token — ventSSO” sor ellentmondhat a ventTask-kiadott kulcsnak. Ha a contract-guard elutasítja, a ventSSO-oldali (agent / M2M) út kell. Ez cross-repo munka és csúszás.
6. **Automatizáció-viharok** az outboxon (tömeges művelet × szabályok). Védelem: depth, rate, auto-pause, saját sor. A bulk-művelet egy eseményként fusson.
7. **Nyilvános link szivárgása.** Képernyőkép, továbbított link, Referer. Védelem: no-referrer edge-szabály (venture-infra) és alapból rejtett felelősök.
8. **AI-kontextus bővítése.** Mások kommentje megy a Claude-hoz. Ehhez kell a DPA / ÁSZF szövegének frissítése (H45 folytatása) és a tulajdonos jóváhagyása. A modell szövege először jelenik meg a felületen: injection-, link- és phishing-kockázat.
9. **KEK-rewrap.** Az aad-eltérés olvashatatlan tokent okoz. Védelem: dry-run, soronkénti tranzakció; a régi kulcs csak 0 sor után vehető ki.
10. **Párhuzamos M6.13.** A doksi-lomtár, a fióktörlés és a workspace-törlés ugyanazokat a fájlokat érinti (`ProjectDocs`, `EraseAccount`, `files`). Az M7 csak a merge után indulhat, különben ütközés lesz.
11. **Időzóna a Timeline-on** (DATE vs. timestamptz): háromzónás teszt kötelező.
12. **Becslési bizonytalanság** a CRDT-nél és az automatizációnál (±50%).

## Becslés

| Csomag | Nap |
|---|---|
| M7.0 | 2 |
| M7.1 KEK | 2,5 |
| M7.2 Doksik | 4 |
| M7.2a Több felelős | 4 |
| M7.3 Mentett nézetek | 3 |
| M7.4 Táblázat | 4 |
| M7.5 Timeline | 5 |
| M7.6 API-kulcsok | 4 |
| M7.7 Webhookok | 5 |
| M7.8 Automatizáció | 6 |
| M7.9 Nyilvános link | 3,5 |
| M7.10 CRDT-infra | 6 |
| M7.11 Közös szerkesztés | 4 |
| M7.12 AI | 4 |
| M7.13 Workspace-közi másolás | 3,5 |
| M7.14 Claude-link | 1,5 |
| M7.15 Review / e2e / deploy | 3 |
| **Összesen** | **≈ 65 munkanap** |

- Kockázati tartalékkal: **≈ 70 munkanap**.
- Ebben nincs benne a Figma 21. sorának elkészítése (ember / design).

## Backlog (amit kitolnék az M7-ből)

- **CRDT a projekt-doksikban** (felület-bekötés; az infra támogatja a `doc` subjectet) — a doksi marad If-Match + összevetés-nézet.
- **„Webhook küldése” automatizáció-akció**, időzített (cron) triggerek, workspace-szintű (projektek közötti) szabályok.
- **ventSSO-tokenes `/v1`-hozzáférés** (agent token exchange, `aud` = ventTask) és **saját MCP-szerver** `/.well-known/oauth-protected-resource`-szal. Ez lenne a Claude → ventTask valódi kétirányú összekötése.
- **Claude Enterprise Compliance API** (projektlista olvasása állapothoz) — csak Enterprise-csomaggal, admin-kulccsal (KEK-sealed).
- **Projekt-szintű AI-összefoglaló** (státuszjelentés-vázlat), AI a doksikban.
- **Nyilvános link mentett nézetre vagy Timeline-ra**, jelszavas nyilvános link.
- **Fájlmásolás workspace-ek között** (bájt-másolat új kulccsal).
- **Gantt kritikus út** és automatikus átütemezés függőség szerint.
- **A korábbi kisebb tételek** változatlanul backlog: push-szundi, ⌘⇧↵, „ugyanazokat a tagokat hívd meg”, `venttask_form_receipt`, PDF-proofing, venture-design paletta / `VtBadge`, `ai_busy` szöveg.

### Új HUMAN-QUEUE-tételek (H69-től)

| # | Tétel |
|---|---|
| H69 | **Figma hiányzik — M7 sor.** Kell: ViewBar „Nézetek ▾” + mentés; Táblázat; Timeline; API-kulcsok; webhook-endpointok + napló; automatizáció-szerkesztő + futásnapló; megosztás-párbeszéd + nyilvános board; CRDT-kurzorok / presence / reset; AI-bontás és -összefoglaló belépői és kártyája; „Másolás másik workspace-be”; Claude-projekt chip / párbeszéd; doksi-sablonválasztó + „Mentés sablonként”; doksi-kép állapotai. |
| H70 | Új függőségek jóváhagyása: yjs, y-protocols, @tiptap/extension-collaboration (+ caret), esetleg virtualizáló. |
| H71 | venture-infra: `/b/*` `Referrer-Policy: no-referrer` az edge-en; kimenő HTTPS-egress a webhookokhoz. |
| H72 | ÁSZF / DPA: AI-összefoglaló (komment- és leírás-adat), nyilvános link, API- és webhook-feltételek. |
| H73 | KEK-rotáció élesben: új kulcs generálása, aktiválás, rewrap, a régi kivétele (ember). |
| H74 | A Claude Teams-hez nincs projekt-API — elfogadható-e a link-only megoldás, „állapot” nélkül? |
| H75 | Kötegelt kérdések a tulajdonosnak: (1) ventTask-kiadott API-kulcs rendben-e (precedens: ventMail)? (2) privát projektre tiltott-e a nyilvános link? (3) automatizáció-lánc max. mélysége 3? (4) mehetnek-e mások kommentjei a Claude-hoz az összefoglalóhoz? (5) a Business-csomag-kötés (spec 16) a számlázásig fails-open? |

### Figma-feltérképezés (fájl `71xORCWJErMdPRuKEqCznp`, oldal `103:413` „26 · ventTask”)

A `get_metadata` a teljes oldalon lefutott. A legutolsó sor a 20. („Gaps”, `152:25690` … `162:26520`); M7-es sor nincs.

**Talált, felhasználható node-ok:**

| Node | Mi az |
|---|---|
| `157:26454` | „State · Docs · empty project” — From template |
| `157:26298` | „State · Docs · editor toolbar” — kép / csatolmány gomb |
| `137:18054` | ⌘K Recent |
| `152:25696` | Jump back in, a `152:25690` keretben |
| `113:1743` | TaskTable (lista) — minta a Táblázathoz |
| `138:18620` | „Table” — minta a Táblázathoz |
| `153:25888` | Naptár-sáv — minta a Timeline-hoz |
| `153:25915` | Mérföldkő — minta a Timeline-hoz |
| `145:23980` | Űrlap „PUBLIC LINK” — minta a nyilvános linkhez |
| `159:26384` | Nyilvános állapot-kártyák — minta a nyilvános linkhez |
| `161:26408` | ICS link-csere / kikapcsolás megerősítéssel — minta az API-kulcshoz |
| `162:26520` | AI-állapotok — minta az M7.12-höz |
| `148:24987`, `148:25288` | AI előnézet — minta az M7.12-höz |
| `117:7881` | „API tokens & webhooks (v1.1)” — csak a Compare plans sora |

**Nincs Figma-keret:**
- Timeline;
- Táblázat nézet;
- mentett nézetek;
- automatizációk;
- API-kulcsok;
- webhookok;
- nyilvános board-link (párbeszéd és nyilvános oldal);
- CRDT-presence / kurzorok;
- AI altask-bontás és összefoglaló;
- workspace-közi másolás;
- Claude-projekt link;
- doksi-sablon mentése / választólistája;
- doksi-kép állapotai.

A KEK-rotációhoz nem kell felület.

Források (Claude Teams API):
- [Compliance API — List projects](https://platform.claude.com/docs/en/api/compliance/apps/projects/list)
- [Claude Enterprise plan](https://claude.com/solutions/enterprise)
- [Claude projects beta on Team and Enterprise](https://claude.com/resources/articles/claude-projects-beta-on-team-and-enterprise)
- [Projektek létrehozása és kezelése](https://support.claude.com/en/articles/9519177-how-can-i-create-and-manage-projects)

### A megvalósításhoz legfontosabb fájlok
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Platform/Infrastructure/CryptoCoreSecretSealer.php
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Platform/Domain/RichText.php
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Tenancy/Http/Middleware/ScopeToWorkspace.php
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Tasks/Domain/Assistant/AssistantTools.php
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Realtime/Providers/RealtimeServiceProvider.php
- /Users/vezertamasdaniel/Developer/venture/venttask/app/Modules/Platform/Infrastructure/DatabaseOutbox.php
- /Users/vezertamasdaniel/Developer/venture/venttask/tests/Architecture/TenantIsolationTest.php