# ADR-0026 — Task másolása workspace-ek között

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a tulajdonos kötegelt jóváhagyására (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.13](../plans/M7-terv.md) · **Figma:** M7.13 `167:26646`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26646>)

## Kontextus

A spec 5.5 szerint workspace-ek között nincs közös projekt, task nem mozgatható át, **másolni lehet**
(v1.1); és a tag más workspace-eiről a többi tag semmit nem lát. A bérlőizoláció (1. szabály) RLS-sel
megy: az `app.workspace_ids` listát a szerver számolja a tagságból, kérésenként egy scope-ban. Egy
workspace-közi másolás az egyetlen művelet, amely szándékosan két bérlőt érint; egy tranzakció, amely
mindkettőbe ír, az RLS-t a lehető legszélesebb scope-ra nyitná. A meglévő `DuplicateTask` (M6.2) a
workspace-en belüli másolatot már tudja; a H51 (1) döntése szerint a másolat fájlt nem visz.

## Döntés

- **Csak másolás.** Végpont: `POST /api/v1/w/{source}/tasks/{task}/copy-to-workspace {workspace_id,
  project_id?, section_id?, options{subtasks, description, labels, custom_fields, due_dates}}`
  (Idempotency-Key, rate limit).
- **Jogosultság:** a forrás-taskot a kérő látja (privát projekt / task: csak a jogosult, 2. szabály). A
  cél-tagságot a szerver számolja (`MyWorkspaces`); nem tag vagy nem látott cél → **404** (a cél
  létezése nem derül ki). A célprojektben szerkesztő vagy magasabb szerep kell; projekt nélkül a cél a
  kérő privát taskja.
- **Kétfázisú futás, soha egy tranzakció két workspace-ben:**
  1. olvasás a **forrás-scope-ban** (`RunsRequestInScope`) egy önálló DTO-ba (csak a kiválasztott
     részek);
  2. írás külön tranzakcióban a **cél-scope-ban** (`SET LOCAL app.workspace_ids` = csak a cél), a
     meglévő `DuplicateTask` / `TaskWrites` író kódjával.
  A DTO-ban forrás-azonosító nem marad, a célba nem kerül (`tasks.copied_from` sincs).
- **Mi jön át és hogyan:**
  - cím, és az opciók szerint leírás, altaskok, határidők;
  - a címke **név szerint** illeszkedik, vagy létrejön, ha a kérő a célban kezelhet címkét; különben kimarad;
  - az egyedi mező **név + típus** szerint illeszkedik, különben kimarad;
  - a forrás @-említése, `taskRef` és `taskCard` csomópontja **sima szöveggé** válik (`MentionRelabel`);
  - a felelős (ADR-0027: minden felelős) csak akkor marad, ha a célban tag, és a célprojektet látja;
  - **nem jön:** fájl, komment, időbejegyzés, követő, függőség, jóváhagyási döntés (H51 (1)).
  A kérő egy riportot kap arról, mi maradt ki (darabszámmal).
- **Aktivitás:** a célban „másik workspace-ből másolva” — a forrás neve nélkül. A forrás aktivitásában
  nincs nyoma (spec 5.5: a többiek nem látják a tag más workspace-eit).
- **Audit:** a célban `task.copied_in` (a kérő, az új task). A forrásban `task.copied_out` a kérővel és a
  forrás-taskkal, **a cél megnevezése nélkül** — az adat kivitelét a forrás adminja az auditban látja, a
  cél workspace kiléte nem derül ki (lásd Nyitott kérdések).
- **Visszavonás:** a célban UndoToken; a másolat a lomtárba kerül (4. szabály).

## Következmények

- Séma nem változik.
- Tesztek: két workspace tagja másol, csak az egyik tagja 404-et kap; a forrás neve és a forrás-személyek
  neve nem kerül a célba; privát forrás-taskot csak a jogosult másolhat; nyers SQL-lel ellenőrizve egy
  tranzakció sem ír két workspace-be; rate limit; TenantIsolation.
- Backlog: fájlmásolás workspace-ek között (bájt-másolat új kulccsal).

## Elvetett alternatívák

- **Mozgatás:** a spec 5.5 kizárja.
- **Egy tranzakció kettős scope-pal:** az RLS-t két bérlőre nyitná egyszerre; hiba esetén keveredés.
- **Aszinkron job a két fázis között:** egy task másolásához felesleges; a szinkron kétfázisú út egyszerűbb
  és azonnal visszavonható.
- **Forrás-hivatkozás a másolaton (`copied_from`):** a cél tagjai a forrás létezéséről tudnának.

## A tulajdonos döntése (2026-12-02)

- A forrás-workspace-ben `task.copied_out` audit-sor készül a kérővel, a cél workspace megnevezése nélkül.

## Korábbi nyitott kérdések (lezárva)

- A forrás-workspace `task.copied_out` audit-sora (cél nélkül) a tulajdonos megerősítésére vár
  (HUMAN-QUEUE H74 (3)): az admin látja, hogy adat ment ki, de azt nem, hová.

## Megvalósítási jegyzet (M7.13, 2026-12-02)

- **Útvonal és scope:** `POST /api/v1/w/{source}/tasks/{task}/copy-to-workspace` a `workspace.phased`
  (`ScopeToWorkspaceInPhases`, Tenancy) middleware mögött: a forrást a szokásos módon oldja fel (nem tag →
  404), de **nem nyit kérés-tranzakciót** — az Action futtatja a fázisokat: (1) olvasás a forrás
  scope-jában, (2) írás az `AsMember`-rel a cél scope-jában, saját tranzakcióban (a tagságot a Tenancy
  számolja; nem tag → 404), (3) `task.copied_out` audit a forrás scope-jában, csak a sikeres másolás után
  (ha ez elbukik, a másolat megmarad és naplózunk — a kliens nem másol újra). A middleware csak a
  `PHASED_ROUTES`-ban felsorolt útvonalon fut; a `TenantIsolationTest` route-bejárója ezt fogadja el a
  `ScopeToWorkspace` helyett.
- **Ki másolhat:** a forrásban mindenki, aki látja a taskot, kivéve a workspace-vendéget (403 `copy_guest`,
  a sablonmentés mintájára); a célprojektben szerkesztő vagy fölötte (csak olvasható → 403
  `copy_project_read_only`, a párbeszéd inline hibája; nem látott → 404); ugyanaz a workspace → 422
  `copy_same_workspace`.
- **Leírás:** a forrás-fázisban a `taskRef` / `taskCard` „#” lesz (`MentionRelabel::toPlainText`); a
  cél-fázisban minden említés sima szöveg: „@Név”, ha a megemlített a cél tagja, különben csak „@”.
- **Címke és mező:** új Fields-kontraktus, `WorkspaceCopies` (név szerinti olvasás és írás). A címke kis- és
  nagybetűtől függetlenül illeszkedik; hiányzó létrejön (`label.created` audit), ha a kérő a célban nem
  vendég. A mező név + típus szerint, az opció név szerint, a személy csak hozzárendelhető tagnál illeszkedik.
  A kimaradtak nevét a válasz `skipped` mezője adja (csak a kérőnek, a célba nem kerül).
- **Felelős:** csak az marad, aki a célban hozzárendelhető (`TaskAssignees::assignable`); a kimaradtak száma
  a válaszban.
- **Visszavonás:** a válasz `undo_token`-je a célban érvényes (`UndoDuplicateTask`, a másolat a lomtárba);
  a felület a Figma szerint „Megnyitás” gombot ad.
- **A párbeszéd listái:** a workspace-lista a shell szerveroldali listája; a cél projektjei és szakaszai a
  célból jönnek (`GET /api/v1/w/{target}/copy-destinations`, normál workspace-scope).
- **Rate limit:** 20 / perc / fő (`throttle:20,1,copy-to-workspace`).
- **Review-javítások (venture-reviewer + venture-security, 2026-12-02):** a `task.copied_out` sor saját
  `request_id`-vel íródik (a két workspace audit-sora nem köthető össze), és ha az írása elbukik, a
  `RecordCopiedOut` job a forrás scope-jában újrapróbálja (10×, backoff; végleges hibánál
  `copy_to_workspace.audit_lost` hibanapló — erre kell riasztás); az app saját hostjára (vagy relatív
  útvonalra) mutató link markja leesik (a szöveg marad), mert forrás-slugot és task-azonosítót vinne;
  címkét csak owner / admin / member hoz létre (engedélylista); a `custom_fields.enabled` nélküli célban
  a mezőértékek kimaradnak; a kimaradt felelősök számáról is szól egy info-toast.
