# PHASE — M6 · v1.1

> **Indítva (2026-11-29).** A tulajdonos döntése: a régi M6-backlog **M7** néven marad (`BACKLOG.md`),
> kivéve, amit a `docs/prompts/M6-v1.1.md` kifejezetten behúz: a **webes push (M6.7)** és a
> **Claude AI-asszisztens (M6.9)**. Ez felülírja a CLAUDE.md korábbi „AI-hívást bekötni (v1-ben nincs)”
> sorát és az ADR-0011-et → ADR-0016.
> **Munkamenet-felülírás (tulajdonos, 2026-11-29):** egy ág (`feat/m6-v1.1`), egy nagy csomag, nincs
> csomagonkénti PR; a PLAN megállás nélkül, jóváhagyás kérése nélkül kerül ide. A prompt „Állj meg és
> kérdezz” pontjai továbbra is érvényesek.

**Cél:** a ventTask élesben, napi használatban is simán működik: a tulajdonos által talált hibák
eltűnnek, és a csapat megkapja azokat a munkaeszközöket, amelyek miatt az Asana / ClickUp / monday /
Trello / Notion nem hiányzik.

**Scope-on kívül:** az M7 backlog (Timeline, Táblázat, automatizációk, mentett nézetek, API és
webhookok, Trello/monday-import, nyilvános board-link, CRDT, mobil natív push, ventVault-driver,
család-integrációk, workspace-közi másolás), a számlázás (M5.1, M5.2) és a v2 Vászon. AI-hívás kizárólag
az M6.9 asszisztensben (ADR-0016). Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

**Olvasandó:** `docs/prompts/M6-v1.1.md` (a teljes brief) · spec 23. fejezet · `docs/venttask-uiux-terv.md`
11. fejezet · `docs/venttask-fejlesztesi-terv.md` 12. fejezet · `docs/design/README.md` „M6” · ADR-0016 ·
Figma `26 · ventTask` 13–19. sor. **A Figma frame-ek „Dev notes” blokkjai kötelező elfogadási
kritériumok.** Ha egy képernyő vagy állapot hiányzik: a csomag megáll, HUMAN-QUEUE „Figma hiányzik: …”.

## Csomagok

| # | Csomag | Figma nodes | Gate | Állapot |
|---|---|---|---|---|
| M6.0 | Hibajavítások B1–B13: favicon, menü-tipográfia, említéslista, link-popover, New task, panel-rács, workspace-menü és -váltó, kontextusmenü-váz, melléklet-konfig, logó-link, összecsukható oldalsáv | `129:12433` `129:12777` `131:13165` `131:13400` `131:13615` `132:14260` `132:14616` `134:15151` `134:15581` `134:15766` | venture-reviewer (+ venture-security: B10 fájl, CORS / CSP) | ✅ kész (2026-11-29). **B1** `favicon.ico` (16/32/48, PNG-képekkel), `favicon.svg`, `icon-32.png` a `scripts/pwa-icons.mjs`-ből (`VtAppIcon app=task`), `<link rel="icon">` az app-, landing- és jogi oldalon (így a hiba-, `/signed-out`, `/offline` oldalon is); a `check-bundle` üres ikonra bukik. **B2** a `<body>` kapja a body-font, szöveg- és háttértokent (a teleportált menük nem serifek); venture-ui PR #22 (H46). **B3** @-lista a közös `.menu-surface`-en, vendég-jelölés, név + e-mail szűrés, a kurzor fölött / alatt, viewportban. **B4** inline link-popover (http(s) / mailto, hibaüzenet, Eltávolítás, Esc, ⌘K a szerkesztőben, a ⌘K-paletta nem kapja meg); natív `prompt` / `alert` / `confirm` tilalom Vitest-őrrel a teljes `resources/js`-en. **B5** a „New task” mindig létrehoz: az első látható csoport tetejére (szekció nélkül a „No section”-be, naptárban mára, más csoportosításnál a csoport értékével), a panel nyílik, a cím fókuszban és kijelölve, Esc elhagyja a mezőt; 1,2 s akcentus-keret; hiba → eltűnik + hibatoast; egy épp úton lévő tábla-olvasás nem tünteti el. **B6** egy rács (132 px + 8 px, érték x = 140, két soros címke-tördelés, csonkolt érték tooltippel) a panel, az ismétlődés / várakozás és a címkék / egyedi mezők soraira. **B7** Members / Import / Settings valódi link `aria-current`-tel; tagnak az Import „nem elérhető” indokkal. **B8** a workspace-váltó `VtDropdown`-ra épül (teleport, `--vt-z-overlay`, 320 px, felfelé fordul). **B9** váz: `useContextMenu` + `ContextMenu` (almenü 120 ms / →, balra fordul, Shift+F10 / Menü-billentyű, szövegmezőben natív), a lista sorain Megnyitás + Kész / Mégsem kész. **B10** egy env-család (`FILES_S3_*`, a `WASABI_*` elavult alias logolva), `init-env.sh` s3-at ír a kulcsokkal, hiányos s3-konfig → 503 + `meta.uploads_available`, `venttask:files:check` (H3 megjegyzés), a négy Figma-állapot (ledobózóna, haladás + megszakítás, „nincs beállítva”, hibás sor + hibatoast Újra-val). **B11** logó + név link a Saját napomra. **B12** kézi összecsukás (gomb + `[`), 72 px rail, 24 px ikonok, tooltip (név + szám), eszközönként és felhasználónként megjegyezve; tableten a rail az alap. **B13** avatar-gomb a kereső mellett (a menü maga M6.1). Tesztek: Vitest (favicon, portál-tipográfia, natív dialógus-őr, LinkPopover, MentionList, floating, RichTextEditor, ContextMenu, useContextMenu, AppShell, WorkspaceSwitcher, TaskPanel, TaskList, useProjectBoard, view, TaskAttachments), Pest (S3Settings, FilesCheckCommand, FilesTest, InitEnvScript), Playwright `tests/e2e/m6-fixes.spec.ts` öt nyelven asztalin és mobilon. **Eltérések:** a rail szélesség-animáció kimarad (szabály: mozgás csak transform / opacity); a rail-tooltip és a kontextusmenü helyi komponens (H48); a telefonon a kontextusmenü (··· / hosszú nyomás) az M6.2-ben jön; a ledobózónából a „max. méret” kimaradt (a kliens nem ismeri a csomag-korlátot); a favicon a dev note szerint a sárga pipa (a Figma-keret rács-glyphje: H47) |
| M6.1 | Shell, fiók, beállítás-modál, ventSSO-profil, OOO, téma, kedvencek, mappák, ikonok, ⌘K legutóbbi, `?` lap | `135:15751` `135:16061` `135:16380` `136:16693` `136:17085` `136:17418` `137:17730` `137:18054` `137:18261` | venture-reviewer + venture-security (identitás-írás, új bérlői táblák, mappa-láthatóság) | ✅ kész (2026-11-29, A + B). **A rész — Avatar-menü** (`129:12433`): a közös `ContextMenu`-n (fejléc: név, e-mail, „Távol …-ig” jelvény), Távollét, Profil és beállítások (`⌘,`), Nyelv és Téma almenü (balra fordul), Billentyűparancsok, Venture-fiók (ventSSO, `return_to`-val), Kijelentkezés; a bal alsó felhasználói sáv ugyanezt nyitja; a nyelvváltás helyben, újratöltés nélkül (`PATCH /me/profile`, hibánál visszaugrik + hibatoast). **Beállítás-modál** (`135:15751` …): 7 fül saját URL-lel (`/w/{slug}/settings/{tab}`, Vissza bezárja, közvetlen megnyitás a `Settings/Personal` oldalon; a régi `/settings/account` és `/settings/notifications` ide vezet), telefonon teljes képernyős lap fül-listával; a beállítások „Saját fiók” része a modált nyitja. **Profil:** `IdentityDirectory::updateProfile` + `writableProfileFields()` (Fake, Null, élő: `name` + `locale` a `VENTSSO_PROFILE_API_LIVE` mögött), előbb ventSSO, utána a `user_profiles` tükör (`display_name`, `job_title`, `department`, `photo_url`, helyi `bio`, `profile_version` If-Match), 600 ms-os mentés elhagyáskor, hiba / 409 → visszaugrik + hibatoast; amit a ventSSO nem ír, az lakatos, csak olvasható, linkkel (H42, `docs/handoff/ventsso-profile-api.md`). **Megjelenés:** téma (sötét / rendszer; világos csak `VENTTASK_LIGHT_THEME` mellett, H43), sűrűség (lista, tábla, Saját nap, Inbox: 32 px), nyelv, időzóna, dátumformátum, hét első napja, toast-idő (visszavonható ≥ 8 s), mozgáscsökkentés — `ui_prefs`, `html[data-theme|density|motion]` szerveren renderelve, `theme-color` meta a tokenből. **Értesítések:** a meglévő beállítás költözött (push / munkanap / heti összefoglaló: M6.7). **Távollét:** `user_out_of_office` (platform, `sub`), saját időzónában, magától lejár; avatar-jel, felelős- és @-lista „Távol …-ig”, nem blokkoló figyelmeztetés helyettes-javaslattal; értesítés csak Inboxba, a napi összefoglaló kimarad. **Billentyűparancsok:** egy regiszter (`useHotkeys.ts` `SHORTCUTS` + `useShortcuts`), a fül ebből generálódik. **Integrációk:** három kártya „később érkezik” jelzéssel (M6.8). Tesztek: Pest (`ProfileSettingsTest`, `OutOfOfficeTest`, `EmailTest` OOO-ág, `PersonalDataExportTest`), Vitest (`AvatarMenu`, `ProfileTab`, `appearance`, `registry`, `AssigneeCell`), Playwright `m6-settings.spec.ts` öt nyelven asztalin és mobilon (41 zöld). **Eltérések:** „Pronouns” mező nem épült (nincs a specben, H49); fotó-feltöltés helyett ventSSO-link; az időzóna helyi marad, amíg a ventSSO nem írja **B rész — oldalsáv és navigáció** (`136:17418`, `137:17730`, `137:18054` + dev note-ok): **N3** kedvencek személyenként (`favorites`): csillag a projektmenüből és a projekt fejlécéből, „Kedvencek” blokk felül, húzással (a blokkba húzott projekt kedvenc lesz) és Alt+↑/↓-val rendezhető; a projekt- és mappasorrend személyenként (`sidebar_preferences`). **N4** mappák (`project_folders`, `projects.folder_id`): workspace-szintűek, owner / admin hozza létre (a „Mappába helyezés → Új mappa…” sorból), nevezi át, törli (visszavonható: a projektjei visszakerülnek) és tesz bele projektet (`PATCH /projects/{id}` `folder_id`, If-Match; más szerepnek 403, idegen mappa 422); az összecsukás személyenként megmarad; a privát projekt a mappában is csak a jogosultnak jön le, a nekem üres mappa rejtett (nem-adminnak 404, nem 403). **U6** ikon: egy emoji vagy Venture-glyph (`ProjectIcon` szabály, szöveg / markup / több emoji 422), a színpötty helyén; beállítás a projektbeállításokban, az új projekt párbeszédben (oldalsáv „+”) és a projektmenü „Ikon” almenüjében. **Projektmenü** a közös `ContextMenu`-n: Kedvenc, Átnevezés (helyben), Ikon, Mappába helyezés, Link másolása, Projektbeállítások, Archiválás (`POST /projects/{id}/archive` + UndoToken); csak ami a szerepnek jár. **U2** „Legutóbb megnyitott” (`recent_items`, Search modul; `PUT /recent/tasks|projects/{id}` a task-panel és a projektoldal megnyitásakor, `GET /recent` max. 10): személyenként és workspace-enként, legújabb elöl, olvasáskor újra ellenőrizve — törölt / nem látható elem kimarad, a task projektje csak látható projektként nevesül; a ⌘K üres állapotában „Legutóbbiak” + „Műveletek” (Új feladat…, Saját napom, Billentyűparancsok …, a jelzés a regiszterből), a Saját napomon „Folytasd, ahol abbahagytad” (5 elem). **U1** `?`-lap (`ShortcutSheet`): bárhol (gépelés közben nem; a `?` karakterre illeszt, Shifttel vagy anélkül), az avatar-menüből és a ⌘K-ból; a `SHORTCUTS` regiszterből generált négy oszlop (Navigáció · Feladatok · Listák és táblák · Szerkesztő), keresés, Esc; Macen ⌘ ⌥ ⇧, máshol Ctrl Alt Shift. **Helyi e2e rate limit:** a `throttle` alias a `ThrottleRequests` alosztály — csak `APP_ENV=local` mellett szorozza a `throttle:N,M` korlátot a `VENTTASK_THROTTLE_MULTIPLIER`-rel (a dev stack `docker-compose.yml`-je 20-at ad az `app` és `horizon` szolgáltatásnak); éles és Pest mindig a leírt korlát (`ThrottleMultiplierTest`), a nevesített limiterek érintetlenek. GDPR: a kedvencek és az oldalsáv-beállítás a tag eltávolításával (`ProjectMemberships::forget`), a legutóbbiak a fióktörléssel (`ForgetErasedRecents`) mennek. Tesztek: Pest (`SidebarTest` 18, `RecentItemsTest` 6, `ThrottleMultiplierTest` 6, `RoleMatrixTest` + `folders.manage` / `folders.move_project` / `favorites.manage`, `TenantIsolationTest` a négy új táblával, `AccountErasureTest`, a 404-bejárók az új route-okon), Vitest (`SidebarProjects`, `ShortcutSheet`, `CommandPalette` legutóbbiak, `useHotkeys` `?`), Playwright `m6-sidebar.spec.ts` öt nyelven asztalin és mobilon (a csak-oldalsáv lépés telefonon kimarad: ott nincs oldalsáv). **Eltérések (H50):** a Saját napom „Jump back in” a blokkok alatt (nincs Figma-keret), az ikonválasztó fix emojikészlet, színválasztó nem épült, a mappa-mezők helyben szerkeszthető sorok, a ⌘K sorain nincs típus-ikon (`VtCommandPalette`), a több-kijelölés (dev note) az M6.2-é, a státuszpötty (N6) az M6.3-é |
| M6.2 | Task-szint: típusok (milestone, approval), dátumtartomány, duplikálás, follow-up, emlékeztető, borítókép, task-hivatkozás, kontextusmenü, navigáció | `138:18615` `138:18792` `138:19620` `139:19635` `139:19947` `139:20343` | venture-reviewer (+ venture-security: `taskRef` szivárgás) | ✅ kész (2026-11-29, A + B). **A rész — T2/T3 típusok:** `tasks.type` (task / milestone / approval, CHECK) + `approval_status` (CHECK, csak approvalnál); vezérlő a sor elején (`TaskLead`: kör, 18 px rombusz `status/warning`, kész → kitöltve; approval: `user-check` négyzet, a döntést nyitja, nem pipál), a milestone címe Medium, jelvény (Rád vár / Jóváhagyásra vár / Változtatás kell / Jóváhagyva / Elutasítva) a listán, a boardon és a panelben; rombusz a boardon és a naptárban. **Döntés** (`POST /tasks/{id}/approval`, If-Match, csak a felelős, mint a saját task kipipálása): a panel tetején a sáv (Jóváhagyom · Változtatás kell · Elutasítom → egysoros, nem kötelező megjegyzés), a fejléc „Kész” gombja a felelősnél eltűnik; Jóváhagyás = kész, a másik kettő nyitva hagyja; `approval` aktivitás (megjegyzéssel) + Inbox a kérőnek (`approval_*`, „Jóváhagyások” értesítés-csoport). **Convert to** (`POST /tasks/{id}/convert`, If-Match, UndoToken): task ↔ milestone ↔ approval ↔ subtask (a szülő ugyanabban a projektben — 422 `parent_not_shared` / `parent_in_subtree`; a részfa `root_id`-ja követi; altask → task a gyökér projektjébe és szekciójába); a visszavonás a típust, a szülőt és a projekt-helyeket is visszateszi. **Importer:** az Asana milestone és approval (+ `approval_status`) típusként jön (a régi „Milestone” címke helyett), az újrafuttatás frissíti. **T4 dátumok:** `start_on <= due_on` CHECK `NOT VALID` (a régi sorok érintetlenek), szerveroldalon a felhasználó időzónájában (időzített határidőnél; Budapest / UTC / Mexikóváros teszt), a kezdés után tolt határidő a kezdést törli, kifejezetten rossz kezdés 422 `start_after_due`; lista „Dec 1 → Dec 5” naptár-ikonnal, kártya „Dec 1 → 5”, panel-chip; a dátum-popover Start / Due kapcsolója (× a kezdésen); naptár-sáv (kezdet / közép / vég, a hét-sor elején újra a cím); QuickAddParser öt nyelvű tartomány („Mar 3-7”, „márc. 3–7.”, „3.–7. März”, „3–7 марта”, „3–7 mar”, `range_start`), a gyors felvétel `start_on`-t ír. **T1:** duplikálás (`POST /tasks/{id}/duplicate`, Idempotency-Key, UndoToken = a másolat lomtárba): leírás, altaskok (rekurzívan, max. 500), felelős, dátumok, címkék és egyedi mezők (`Fields\Domain\Contracts\TaskCopies`), követők, több projekt; az eredeti után, a másoló a szerző, a másolat a panelben nyílik, ⌘D; follow-up (`POST /tasks/{id}/follow-up`): választható projekt / szekció, felelős, határidő, opcionálisan az eredeti kipipálása (If-Match), `follow_up_of` + aktivitás mindkét oldalon, a panelben „Follow-up ehhez: …” (nem látható eredetinél „korlátozott feladat”, cím nélkül). **T8 emlékeztető:** `task_reminders` (bérlői, RLS, `sub`, `remind_at` UTC, pending / done / dismissed, `auto`), saját — másé 404; csengő a Határidő sorában (1 óra múlva · Holnap 9:00 · Jövő hétfő 9:00 · dátum és idő), a chip a határidő mellett, törlés UndoTokennel; `notifications:reminders` percenként → Inbox (`reminder`, „Határidő” szűrő), e-mail a beállítás szerint (alapból ki), `ReminderFired` outbox-esemény a böngésző-pushnak (M6.7 hook); automatikus „1 nappal előtte” / „a határidő napján” 9:00-kor a felelős időzónájában (Beállítások → Értesítések és a csengő-menü). GDPR: fióktörléskor mennek, a személyes exportban benne vannak. **T7 borító:** `tasks.cover_file_id` (→ `files`, SET NULL); csak a task saját, `clean`, képes, bélyegképes melléklete (`Files\Application\Queries\CoverImages`, 422 `cover_not_allowed`), a boardon a bélyegkép-variáns rövid életű URL-je, 120 px (telefonon 96), `object-fit: cover`, alt = fájlnév; „Legyen borító” a mellékletek között; a kapcsoló a nézet-beállításban (`card.cover`). Tesztek: Pest `TaskLevelTest` (23), `QuickAddParserTest` tartományok (19), `ImportRunTest` típusok, `RoleMatrixTest` (+ approval.decide_own / _other, task.convert / duplicate / follow_up, reminder.manage), `TenantIsolationTest` (`task_reminders`), a 404-bejárók az új route-okon; Vitest (`kinds`, `tasklevel`, `calendar` sáv); Playwright `m6-tasks.spec.ts` öt nyelven asztalin és mobilon (40 zöld). **Eltérések (H51):** a duplikálás „mellékletek hivatkozásként” opciója kimaradt (a Files modul egy fájlt egy taskhoz köt), az opciókat a böngésző jegyzi meg; approval-sáv a Saját napomban / Inboxban nem épült (nincs Figma); a dátum-popover tartomány-kiemelése venture-ui-ra vár (`docs/handoff/venture-ui-datepicker-range.md`); a borító-kapcsoló felülete az M6.3 kártya-panelé **B rész — T9 task-hivatkozás** (`139:20343` + dev note-ok): a `RichText` allowlist `taskRef` node-ot kap (csak `id` + `workspace`, cím soha; hibás, tartalmas vagy más workspace-be mutató node eldobva; Pest `RichTextTest`); `#` vagy `[[` után „Link a task” lista (Meilisearch, csak ez a workspace, ↑↓ Enter; üresen a legutóbb megnyitottak); élő chip (típusjel, cím, szekció / „Kész”), valódi link: sima klikk a panelben nyit, ⌘-klikk új lapon; `GET /task-refs?ids[]=` (max. 50) a nézőnek oldja fel — privát, privát projektbeli, törölt, idegen workspace-beli és nem létező task **ugyanaz** a `{id, restricted: true}` („Korlátozott feladat”, cím és létezés-szivárgás nélkül; 1., 2. szabály); a hivatkozott task idővonalán „X hivatkozott erre a feladatra itt: …” (`task_ref` aktivitás, egyszer), csak annak, aki a forrást látja. **Kontextusmenü (B9 vége, `129:12777`):** egy elemlista (`taskMenu.ts` + `useTaskMenu`) a lista során, a board kártyáján, a naptár pillén, a Saját napom során és a ⌘K task-találatán: Megnyitás, Új lapon (⌘↵), Link másolása, Kész / Nem kész, Altask hozzáadása, Duplikálás…, Follow-up, Konvertálás → (task / milestone / approval / altask ehhez…), Áthelyezés szekcióba →, Hozzáadás projekthez →, Felelős →, Határidő → (ma / holnap / jövő hét / nincs), Prioritás →, Emlékeztető →, Törlés (UndoToken); ami nem jár, rejtett; a sor nyitott menü alatt kijelölt; több kijelölt sornál a menü tömeges (Kész, Áthelyezés, Felelős, Határidő, Prioritás, Törlés); a dialógusos pontok a panelt nyitják a dialógussal (`intent`); szekció: a board-oszlop ··· és a fejléc / lista-csoport jobb klikkje ugyanazt a `ContextMenu`-t nyitja; projekt az oldalsávon: az M6.1 menüje; telefonon ··· gomb és hosszú nyomás (ha nem indul húzás). **U3:** minden task-sor (lista, board, naptár, Saját napom) valódi `<a href>` (`?task=`), ⌘ / Ctrl- és középső klikk új lapon, sima klikk a panel; a projektsorok már linkek. **U1:** Shift-klikk tartomány, ⌘ / Ctrl-klikk (a címen kívül) egyenként, Shift+↑/↓ bővít, Esc törli; a tömeges sáv a boardon és a Saját napomon is (ott Határidő / Prioritás / Kész / Törlés). **Világos téma (H43 ✅):** `@venture-co-group/design` 2.5.0, `VENTTASK_LIGHT_THEME` alapból be (vészkapcsoló), a „Rendszer” élőben követi az eszközt és első festéskor a `Sec-CH-Prefers-Color-Scheme` hintből oldódik fel, `data-app="task"` a `<html>`-en, a WCAG-audit mindkét témán; a Figma `app/*`-szöveg helyén szöveg-token (fülsáv, altask-számláló, Saját napom arány, címke-chipek). Tesztek: Pest `TaskRefTest` (9), `RichTextTest` (+3), `RoleMatrixTest` (`task.ref_read`), `ProfileSettingsTest` (téma, hint), a 404-bejárók az új route-on; Vitest (`taskRefs`, `taskMenu`, `TaskList`, `Show`, `appearance`, `AvatarMenu`); Playwright `m6-tasks-b.spec.ts` öt nyelven asztalin és mobilon (46 zöld), `a11y.spec.ts` öt nyelven × két téma × asztal / mobil. A régi e2e-k az új viselkedéshez igazítva (naptár-pill link, „Open” pontos név, a téma-teszt a világos alapértelmezéssel, ⌘K a shell betöltése után, a tartomány-teszt dátumfüggetlen). A naptár-nézet saját chunk lett (a projektoldal első látogatása a 240 kB-os budget alatt). **Eltérések (H52):** a ⌘-klikk a címen új lap, a soron jelölés; a ⌘K-találat és a Saját napom menüje szűkebb; a hosszú nyomás a boardon emel, helyben elengedve menü; „Korlátozott feladat” és a lista alsora `text/secondary` (AA) |
| M6.3 | Nézetek: swimlane, kártya-megjelenés, projekt-státusz, Workload, Dashboard | `140:20912` `140:21393` `141:21436` `141:21924` `139:19947` | venture-reviewer | ☐ (A rész kész, 2026-11-29; B rész: N8 Workload, N9 Dashboard). **A rész — N1 swimlane** (`140:20912` + dev note-ok): a board „Sávok” menüje: nincs / felelős / prioritás / címke / bármely egyszeres választású egyedi mező; a sávok a teljes oszlopsort ismétlik (fejsor az oszlopnevekkel és darabszámmal), a „nincs érték” sáv az utolsó; a sávfej: chevron, felelősnél avatar, név, „N nyitott”, borostyán „elérte a WIP-korlátot”, ha a személy nyitott taskjai egy oszlopban elérik az oszlop korlátját; sávonként összecsukható (egy sor darabszámmal); a húzás sávok között a mezőt állítja (felelős / prioritás: task-PATCH If-Match; címke / mező: a `PUT …/labels` és `…/fields/{id}` új, **opcionális If-Match**-e, elavult verzió → 409 az aktuális taskkal), sávon belül oszlopok között a szekciót mozgatja, mint eddig; optimista, hibánál visszaugrik + hibatoast, siker után Visszavonás-toast; billentyűzet / telefon: a kártya menüjében „Áthelyezés sávba” a szekció mellett; telefonon a sávok egymás alatt, a fej balra ragad, oszloponkénti lapozás marad. Beállítás személyenként a nézet-preferenciában (`lanes`: `by`, `field`, `collapsed` max. 20). **N2 kártya-megjelenés** (`139:20278`): a board „Kártya” popovere: borító, felelős, határidő / dátumok, prioritás, címkék, altask-számláló, mellékletszám, egyedi mezők (max. 4); saját felülírás (`card` a nézet-preferenciában, az M6.2 `card.cover`-e beleolvadt), „Vissza a projekt alapértelmezéséhez”; a projekt-admin „Legyen ez a projekt alapértelmezése” (`projects.card_defaults`, `PATCH /projects/{id}` If-Match, csak admin); a beépített alap: minden be, a „kártyán látszik” jelölésű mezők. A board kártyája saját komponens (`BoardCard.vue`). **Séma:** a `lanes` + `card` a `view_preferences.board` új jsonb oszlopba (2 KB CHECK) — a `preferences` 4 KB-os CHECK-je a legnagyobb érvényes dokumentummal ~3,9 KB, a lazítás DROP lett volna (a kliens továbbra is egy dokumentumot küld / kap). **N6 projekt-státusz** (`140:21393` + dev note-ok): `projects.status` (CHECK, a legutóbbi jelentésé), `projects.status_reminders`, új bérlői `project_status_updates` (RLS, `deleted_at` a Visszavonáshoz); pirula a projektcím mellett (állapot nélkül „Állapot megadása”, telefonon külön sorban), pötty az oldalsávon és a projektlistán; „Státuszjelentés” párbeszéd: öt állapot, Tiptap-szöveg (szerveroldali allowlist), opcionális sablon (Mi készült el / Mi következik / Kockázatok), „N követő kapja · Inbox + e-mail”, előzmények (legújabb elöl, szerző, dátum); közzététel admin + szerkesztő (más 403, nem látható 404), a szerző 15 percig szerkeszt (`edit_window_closed`), törlés a szerzőnek / projekt-adminnak UndoTokennel (az állapot visszaáll); optimista + visszaugrás. **Értesítés:** `ProjectStatusPosted` outbox-esemény → `status_update` a követőknek (explicit tagok + akik csillagozták, ha látják; nem a szerzőnek, nem aki némította), új „Projekt-státusz” értesítés-csoport (Inbox + e-mail, OOO „csak Inbox” szerint), az Inbox-sor a projektet nyitja (`?status=1`), és eltűnik, ha a projekt már nem látható; **heti emlékeztető** (`notifications:status-reminders`, hétfő 07:00 UTC) a projekt-adminoknak, ha 7 napja nincs jelentés — kikapcsolható a projektbeállításokban, kész / archivált projektnél és OOO alatt nincs, hetente egyszer. GDPR: a fióktörlés a mások összecsukott sávjaiból is kiveszi az azonosítót. Tesztek: Pest `ProjectStatusTest` (12), `BoardLayoutTest` (5), `RoleMatrixTest` (+ `status.post`, `status.read`, `card.defaults`, `card.own`), `TenantIsolationTest` (`project_status_updates`), `GuestWalkerTest` (`{update}`), `AccountErasureTest` (sávok); Vitest `lanes.spec` (5), `TaskBoard.spec` (+4 sáv / kártya), `taskMenu.spec` (+1); Playwright `m6-views.spec.ts` öt nyelven asztalin és mobilon, a WCAG-audit a sávos boardon, a kártya-popoveren és a státusz-párbeszéden mindkét témán. A státusz-párbeszéd saját chunk (a szerkesztővel), a projektoldal a 240 kB-os budget alatt. **Eltérések (H53):** a követő-fogalom, az admin-alapértelmezés kezelője, a sablon-gomb és a csak olvasó párbeszéd Figma nélkül épült; a címke-sáv az első címke szerint; a heti emlékeztető fix UTC-időpont; az E1-üzenetek és a heti összefoglaló státusz-blokkja az M6.6 / M6.7-é |
| M6.4 | Idő: becslés, időmérés, stopper, CSV, fókuszmód + Pomodoro | `142:21718` `142:22586` | venture-reviewer | ☐ |
| M6.5 | Sablonok: projekt- és task-sablon | `143:22216` `143:22557` `143:22798` | venture-reviewer | ☐ |
| M6.6 | Együttműködés: projekt-üzenetek, doksik (wiki), nyilvános űrlap, proofing | `144:23287` `144:23628` `145:23561` `145:24047` `145:24140` | venture-reviewer + venture-security (E3 kötelező; E4 fájl) | ☐ |
| M6.7 | Értesítések: Web Push, „ne zavarj”, ventMail összefoglaló | `136:16693` `146:25502` | venture-reviewer + venture-security (feliratkozás-token, VAPID) | ☐ |
| M6.8 | Integrációk: ICS-feed, e-mailből task, Google Drive-link | `136:17085` `146:24278` `146:24601` | venture-reviewer + venture-security (token, bejövő e-mail, külső OAuth) | ☐ |
| M6.9 | Claude AI-asszisztens: prompt → terv → előnézet → alkalmazás | `148:24987` `148:25288` `146:24278` | venture-reviewer + venture-security | ☐ |

Review-rend (tulajdonosi felülírás): csomagonként csak `make check` + saját tesztek; a **fázis végén
egyetlen** venture-reviewer a teljes ágra, venture-security a fenti oszlop szerinti csomagokra; a
megállapítások javítása után push + deploy (a push és a deploy előtt nincs PR-nyitás).

## Fázis-PLAN

### Csomagsorrend

M6.0 → M6.1 → M6.2 → M6.3 → M6.4 → M6.5 → M6.6 → M6.7 → M6.8 → M6.9. Függőségek: M6.2 a kontextusmenü
és a mappa (M6.1) után; a Workload / Dashboard (M6.3) a becslésre (M6.4) is épít — a becslés-alapú
kártyák az M6.4-ben kapcsolnak be, addig a taskszám az alap; az űrlap és a proofing (M6.6) a task-
hivatkozásra (M6.2) és a Files úton; a push (M6.7) az emlékeztetőre (M6.2) és a beállításokra
(M6.1); az AI (M6.9) minden korábbi Actionre.

### Sémaváltozások

Minden új bérlői tábla `Schema::workspaceTable()`-lel (`workspace_id` + RLS-policy), a
`TenantIsolationTest` valódi PostgreSQL-en bővül; a platform-szintű (nem bérlői) táblák a
`user_profiles` mintájára a reflexiós teszt allowlistjére kerülnek, `sub`-ra kulcsolva.
Elnevezés a meglévő mintát követi (ULID `id`, `sub` string(255), `*_at` timestampTz, `version`).

| Csomag | Változás |
|---|---|
| M6.0 | nincs séma. Config: `FILES_S3_*` az egyetlen env-család, a `WASABI_*` elavult alias (figyelmeztető log) |
| M6.1 | `user_profiles` (Accounts, platform-szintű): `display_name`, `job_title`, `department`, `photo_url`, `profile_version` (If-Match); a tükör, nem igazság. A helyi beállítások a meglévő `ui_prefs` jsonb-ben (téma, sűrűség, dátumformátum, toast-idő, mozgás, rövidítések). Új `user_out_of_office` (platform-szintű: `sub`, `starts_on`, `ends_on`, `message`, `delegate_sub`). `notification_preferences.settings` jsonb bővül (csendes órák, munkanapok, összefoglaló gyakorisága), nincs új tábla. Új bérlői: `favorites` (`project_id`, `sub`, `position`), `project_folders` (`name`, `position`) + `projects.folder_id`, `sidebar_preferences` (`sub`: mappa-összecsukás, projektsorrend), `recent_items` (`sub`, `item_type`, `item_id`, `opened_at`, felhasználónként 10 db). `projects.icon` már van (string 32, emoji elfér) |
| M6.2 | `tasks`: `type` (`task` / `milestone` / `approval`, CHECK), `approval_status` (nullable, CHECK), `follow_up_of` (nullable), `cover_file_id` (nullable → `files`, SET NULL); a `start_on` **már létezik** — csak `start_on <= due_on` CHECK. Új bérlői `task_reminders` (`task_id`, `sub`, `remind_at` UTC, `state` pending / done / dismissed, `auto`). A döntések az `activities`-be mennek. `external_refs` típus-leképezés az importerben |
| M6.3 | `projects`: `status` (nullable, CHECK), `card_defaults` jsonb. Új bérlői `project_status_updates` (`project_id`, `status`, `body` Tiptap jsonb, `created_by`). A swimlane- és kártya-felülírás a meglévő `view_preferences.preferences`-ben (4 KB-os CHECK: ellenőrizni). Új bérlői `member_capacity` (`sub`, `hours_per_week`). A Dashboard csak olvasó lekérdezés (a burn-up a `created_at` / `completed_at`-ből, nincs pillanatkép-tábla) |
| M6.4 | `tasks.estimate_minutes`. Új bérlői `time_entries` (`task_id`, `sub`, `started_at`, `ended_at` null = fut, `minutes`, `note`, `source` timer / manual); felhasználónként egy futó stopper részleges egyedi indexszel, a konfliktus-hiba nem árulhat el más workspace-beli taskot |
| M6.5 | Új bérlői `project_templates` (a spec 15.1 már említi; `kind` project / task, `scope` workspace / personal, `owner_sub`, `payload` verziózott jsonb pillanatkép, `version`). A `projects.template` marad az onboarding-sablon azonosítója |
| M6.6 | Új bérlői: `project_posts` (`project_id`, `author_sub`, `body` jsonb, `pinned_at`, `edited_at`, `deleted_at`, `version`), `project_docs` (`project_id`, `parent_id`, max. 2 szint, `title`, `body`, `position`, `version`, `updated_by`), `project_doc_versions` (utolsó 50), `forms` (`project_id`, `section_id`, mező-leképezés jsonb, `token_hash`, `enabled`), `form_submissions` (`form_id`, `task_id`, `submitter_email`), `file_pins` (`file_id`, `x`, `y` arányban, `resolved_at`, `subtask_id`). A `comments.task_id` nullable lesz, mellé `post_id` / `pin_id` (CHECK: pontosan egy). **Döntendő a PLAN-ben (security):** a nyilvános űrlap token → workspace feloldása RLS alatt (szűk `SECURITY DEFINER` függvény vagy platform-szintű token-tábla) |
| M6.7 | Új platform-szintű `push_subscriptions` (`sub`, eszközönként, `endpoint`, kulcsok envelope-titkosítva, `locale`, `last_used_at`); kijelentkezéskor törlődik. Az összefoglaló a `digest_runs`-t bővíti (gyakoriság-kulcs) |
| M6.8 | Új platform-szintű `calendar_feeds` (`sub`, `token_hash`, `project_ids`, `include_description`, `revoked_at`), `inbound_addresses` (`sub`, `token_hash`, `revoked_at`). Új bérlői `workspace_integrations` (`kind`, `enabled`, `allowed_domains`), `drive_links` (`task_id`, `drive_id`, `kind`, `name`, `mime`, `icon`, `web_view_link`, `linked_by`). Platform-szintű `oauth_connections` (`sub`, `provider`, envelope-titkosított refresh token, `VENTTASK_TOKEN_KEK`, `revoked_at`) |
| M6.9 | Új bérlői `ai_requests` (`sub`, tokenszám, tool-nevek, állapot, `undo_token_id` — **tartalom nélkül**; a havi keret ebből számolódik). A workspace-szintű kapcsoló és a keret nem új tábla: `workspace_integrations` `kind = ai`. Új config: `CLAUDE_LIVE`, modell, kulcs |

### Cross-repo (a ventTaskból nem szerkesztünk `@venture/*` csomagot)

| Repó | Teendő | Állapot |
|---|---|---|
| `venture-ui` | PR, ha a portál-gyökér (`VtMenu` / `VtPopover` teleport) nem tokenezett (M6.0 B2); téma-váltásnál nem-tokenes komponensek javítása | feltételes, a vizsgálat után |
| `venture-design` | `data-theme="light"` értékkészlet a „Light (proposal)” Figma-mód alapján — **csak javaslat**, a család többi appjára is hat: tulajdonosi jóváhagyás nélkül nem készül PR (állj meg) | jóváhagyásra vár |
| `ventsso` | issue-tervezet: profil-író Admin / Account API (név, megjelenített név, fotó-feltöltés, nyelv, időzóna, beosztás, részleg; `Idempotency-Key`, `If-Match`) | tervezet, M6.1-ben |
| `ventmail` | inbound routing (`<token>@in.task.ventureco.app`); `venttask_digest` sablon-változás | HUMAN-QUEUE |

### Várható HUMAN-QUEUE-tételek (a csomagnál kerülnek be, dátummal; H38-tól)

| Várható # | Tétel | Csomag |
|---|---|---|
| H38 | Google Cloud projekt, OAuth-kliens (web), Picker API-kulcs, consent screen verifikáció, engedélyezett originek (csak `drive.file`) | M6.8 |
| H39 | VAPID-kulcspár az éles env-be | M6.7 |
| H40 | ventMail inbound routing (`in.task.ventureco.app`, aláírt webhook) | M6.8 |
| H41 | ventMail `venttask_digest` sablon-változás (H4 mintára) | M6.7 |
| H42 | ventSSO profil-író API (és fotó-feltöltés); amíg nincs: a mező csak olvasható + link | M6.1 |
| H43 | venture-design világos téma jóváhagyása | M6.1 |
| H44 | Claude API-kulcs, modell, havi költségkeret (közös Venture AI-réteg) | M6.9 |
| H45 | ÁSZF / DPA AI-feldolgozási kiegészítés | M6.9 |
| H3 | frissül: `venttask:files:check` eredménye és a teendő (M6.0 B10) | M6.0 |

Minden `*_LIVE` flag (`CLAUDE_LIVE`, `GOOGLE_DRIVE_LIVE`, ventMail inbound, push) és Null-driver-csere
emberi lépés.

### Dashboard-grafikonok: döntés

Nincs új függőség: **saját SVG-grafikonok** a design-tokenekből (oszlop, vonal / burn-up, fánk),
a Dashboard saját chunk, a `scripts/check-bundle.mjs` őr alatt. Chart-könyvtár (nem Venture-függőség)
csak a tulajdonos jóváhagyásával jöhet.

### Meghozott döntések (tulajdonos, 2026-11-29 — nem nyitjuk újra)

- A profil „bio” (rövid bemutatkozás) helyi ventTask-mező (a ventSSO profilmezői között nincs).
- Világos téma: a ventTask-oldal (`data-theme`, megőrzés, `theme-color` meta, váltó) feature flag mögött,
  alapból KI (`venttask.features.light_theme`, `VENTTASK_LIGHT_THEME`); saját színtoken ebben a repóban
  nincs; a `venture-design` PR csak javaslat-tervezet (nem merge-ölünk), HUMAN-QUEUE a jóváhagyáshoz.
- Dashboard-grafikonok: kézzel írt SVG a design-tokenekből, új függőség nélkül.
- Minden új, nem Venture-függőség tulajdonosi jóváhagyást kér → nem kerül be; más út vagy HUMAN-QUEUE.

## Definition of Done (M6)

- [ ] M6.0–M6.9 kész; a fázis végén egy `venture-reviewer` a teljes ágra, `venture-security` a fenti csomagokra, a megállapítások javítva
- [ ] spec + UI/UX terv + fejlesztési terv + Figma-node-térkép frissítve (`/spec-sync`)
- [ ] Playwright öt nyelven, asztalin és mobilon, sötét és világos témán
- [ ] `TenantIsolation`, `ModuleBoundaries`, `RoleMatrix`, `I18nCoverage` zöld
- [ ] `HUMAN-QUEUE.md` új tételei dátummal (Google Cloud, VAPID, ventMail inbound + digest-sablon, ventSSO profil-API, venture-design világos téma, Claude API-kulcs és keret, ÁSZF/DPA AI-kiegészítés)
- [ ] `make check` zöld, tag `m6`; utána push + deploy

A brief csomagonkénti tagje (`m6.0`) és PR-ja a tulajdonosi felülírás miatt elmarad: egy ág, egy `m6` tag.

---

## Előző fázis — M5 · SaaS-élesítés (számlázás nélkül)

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

### Csomagok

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

### Definition of Done (M5 = v1 kész, számlázás nélkül)

- [ ] a spec 22. sikerkritériumai mérve
- [ ] mind az öt nyelv 100% kulcslefedettség, 0 csonkolt felirat a DE/RU Playwright-képeken
- [ ] 0 workspace-ek közti szivárgás (bejárók, izolációs teszt)
- [ ] a Venture Asana-fiókjai kiváltva (emberi lépés: M5.8, H9)
- [ ] `HUMAN-QUEUE.md` üres vagy dátumozott
- [ ] `make check` zöld

A fázis végén: tag `m5`.

### A fázisvégi review után nyitva (M4)

- Ugyanaz a projekt más formátumban (pl. előbb CSV, aztán JSON) újraimportálva a taskokat a
  régi helyükön frissíti, de új, üres projektet is létrehoz (a CSV-ben nincs projektazonosító) —
  egy projektet egy formátumban érdemes behozni.
- A visszavonás a meglévő projektben létrehozott szekciókat és a futás meghívóit nem vonja vissza;
  a frissített taskok követőit, címkéit és mezőértékeit sem állítja vissza (ezeket csak hozzáadja).
- A munkaterület-archívum egyetlen JSON-ként épül a memóriában (nagy munkaterületnél streamelni kell).

### Az M4.4 nyitott követői

- Az export a projektek, taskok, mezők és kommentek tábláit közvetlenül olvassa (csak olvasás, RLS
  alatt) — modulonkénti Queries mögé kell kerülnie, mint a többi felsorolt nyers SQL-nek.
- A munkaterület-archívum a projektekhez nem tartozó privát taskokat nem tartalmazza (azok csak a
  saját gazdájuknak láthatók); a „···” projektmenüből még nem indítható export (csak a Beállításokból).

### Az M4.2 nyitott követői

- Futás közbeni „Szünet” (a Figmában van; a spec nem írja) — most csak megszakítás van.
- Az import állása globális toastban és az Inboxban, ha a varázsló be van zárva (spec 11.2/5) —
  most a varázsló élőben követi (saját csatorna + lekérdezés).
- Az Asana-csapatnév mint projektnév-előtag (csak az API-úton van csapat: M4.3).

### Az M3-ból áthozott követők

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

### Előző fázis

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
