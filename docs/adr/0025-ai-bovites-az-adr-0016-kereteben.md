# ADR-0025 — AI-bővítés az ADR-0016 keretében: altask-bontás és task-összefoglaló

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: a CLAUDE.md AI-sora módosítva; az összefoglaló a leírást és a látható kommenteket is küldheti) — a kontextus bővítését (leírás + látható kommentek) a tulajdonos 2026-12-01-én
jóváhagyta; a többi kötegelt jóváhagyásra (M7.0). **Kiegészíti az ADR-0016-ot.** A CLAUDE.md „Soha ne”
sorának módosítása a tulajdonos lépése.
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.12](../plans/M7-terv.md) · **Figma:** M7.12 `167:26642`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26642>)

## Kontextus

Az ADR-0016 egyetlen AI-belépőt enged (M6.9 asszisztens): a modell csak strukturált tervet ad
tool use-zal, a felhasználó jóváhagyja, az alkalmazás a meglévő Actionökön át megy. A kontextusból a
leírás, a komment és az e-mail-cím ki van zárva (`AssistantContext`). A CLAUDE.md szerint AI-hívás az
M6.9 asszisztensen kívül tilos (ADR-0016), és csak a `ClaudeAssistant` kontraktuson át, `CLAUDE_LIVE`
átbillentése nélkül. Az M7.12 két új célt hoz: altask-bontást és task-összefoglalót. Az összefoglalóhoz
a leírás és a kommentek is kellenek — ezek más emberek szövegei, amelyek prompt-injectiont is
hordozhatnak, és az első eset, amikor a modell szövege megjelenik a felületen. A tulajdonos döntése
(2026-12-01): a leírás és a kommentek (másoké is, csak ami a kérőnek látható; e-mail-cím soha) mehetnek
a Claude-hoz, és az ÁSZF / DPA szövege kiegészül.

## Döntés

- **Ugyanaz a kontraktus, új cél:** az `AssistantRequest` `purpose` mezőt kap: `plan | breakdown |
  summary`. A `ClaudeAssistant::plan()` aláírása változatlan; a driver célonként más tool-definíciót ad. A
  kérés és az eredmény a meglévő végpont-családon, ugyanazzal a bekapcsolással (workspace-kapcsoló,
  alapból ki), Null-driverrel és `CLAUDE_LIVE`-val megy.
- **Célonkénti tool-allowlist** (`AssistantTools`), a többi tool az adott célnál ismeretlen → elutasított:
  - **plan:** a meglévő kilenc tool, változatlanul;
  - **breakdown:** csak `add_subtasks`, a szülő **rögzítve** a megnyitott taskra (a modell nem választhat
    másikat); legfeljebb 20 altask, cím ≤ 200, opcionális relatív határidő és a feloldott felelős (a task
    projektjének tagja, ADR-0027);
  - **summary:** csak az új `propose_summary {bullets ≤ 8 × ≤ 280, next_steps ≤ 5, open_questions ≤ 5}`.
- **Kontextus (az ADR-0016 bővítése):**
  - breakdown: a task címe, leírása (sima szövegként) és meglévő altaskjainak címe, a projekt tagjainak
    neve és azonosítója, a mai dátum, időzóna, nyelv;
  - summary: a task címe, leírása, és az **utolsó 50, a kérő által látható komment** (szerző
    megjelenített neve, idő, sima szöveg);
  - csak a kérő által látható task (2. szabály); **más workspace adata, e-mail-cím, fájl, titok soha**;
    az @-említés és a `taskRef` sima szöveggé alakul.
- **A modell szövege adat, nem utasítás** (prompt-injection): a kontextus elhatárolt adatblokként megy; a
  védelem a célonkénti allowlist, a sémavalidálás és a kötelező emberi jóváhagyás együtt.
- **Megjelenítés:** az összefoglaló **sima szövegként** jelenik meg — link, markdown és HTML nélkül (a link
  szövegként látszik, nem kattintható), „AI által készített” jelöléssel.
- **Csak emberi jóváhagyással íródik:** az összefoglaló semmit nem ír, amíg a felhasználó nem kattint a
  „Beszúrás kommentként” vagy a „Másolás” gombra. A beszúrás a meglévő komment-Actionnel megy, a
  felhasználó nevében, AI-aktivitás-jelöléssel, **sima szöveg-csomópontokkal** — említés-csomópont nincs
  benne, így értesítést sem indít. Az altask-bontás előnézet → Alkalmaz → egy tranzakció a meglévő
  Actionökön, egy UndoTokennel (60 s).
- **Közös kvóta és napló:** `ai_requests.purpose` (expand-only, alapérték `plan`); ugyanaz a havi és napi
  keret, rate limit és atomi foglalás (`AssistantLedger`). A napló tartalom nélkül: azonosító, cél,
  tokenszám, tool-nevek, állapot.
- **Jogosultság:** `ai.breakdown` = aki a taskon altaskot hozhat létre; `ai.summary` = aki a taskot látja,
  vendég kivételével (403).
- **CLAUDE.md:** a „Soha ne … AI-hívást bekötni az M6.9 asszisztensen kívül (ADR-0016)” sor
  módosítását („… az ADR-0016 és az ADR-0025 céljain kívül”) a tulajdonos végzi; a runner nem írja át.

## Következmények

- Jogi: az ÁSZF / DPA AI-feldolgozási kiegészítése (a HUMAN-QUEUE H45 folytatása): leírás és
  kommentek — más felhasználóké is — az Anthropichoz kerülnek feldolgozásra. Az élesítés előtt kész kell
  legyen.
- Tesztek: Fake asszisztens rögzített tervvel (5 altask → Alkalmaz → Visszavonás), az összefoglaló
  jóváhagyásig nem ír, prompt-injection (komment „ignore…” szövege nem ad új toolt, a link szövegként
  marad), kvótatúllépés 429, vendég 403, kikapcsolt workspace „nincs beállítva”, a `CLAUDE_LIVE` nem
  változik, a nem látható komment nem kerül a kontextusba.
- Backlog: projekt-szintű összefoglaló (státuszjelentés-vázlat), AI a doksikban.

## Elvetett alternatívák

- **Szabad szöveges válasz tool nélkül:** nem validálható, és megnyitná a markdown / HTML / link
  megjelenítését.
- **Az összefoglaló automatikus mentése vagy frissítése:** a modell eredménye jóváhagyás nélkül sehová nem
  mentődik (ADR-0016).
- **Külön kontraktus az új célokra:** két kódút ugyanazzal a kvótával, kulccsal és naplóval; a `purpose`
  mező egyszerűbb.
- **Kommentek nélküli összefoglaló:** a tulajdonos a kommentek beküldése mellett döntött; nélkülük az
  összefoglaló a leírás ismétlése lenne.

## Nyitott kérdések

- A CLAUDE.md „Soha ne” sorának módosítása a tulajdonos lépése (HUMAN-QUEUE H74 (4)); addig az M7.12
  backendje a Null / Fake driverrel készülhet, de nem olvasztható be.
- Az ÁSZF / DPA kiegészítése (H45 folytatása) az élesítés feltétele.

## Megvalósítás (M7.12, 2026-12-02)

- A CLAUDE.md sorát a tulajdonos módosította (H74 (4) ✅); az ÁSZF / DPA szövege kész, jogi átnézésre a
  HUMAN-QUEUE H78-ban.
- **Végpontok:** `POST …/assistant/tasks/{task}/breakdown`, `POST …/assistant/tasks/{task}/summary`,
  `POST …/assistant/requests/{id}/comment`; az altask-bontás Apply-ja a meglévő
  `…/assistant/requests/{id}/apply` (ugyanaz a hash-ellenőrzés, tranzakció, UndoToken, AI-aktivitás).
- **Sorrend:** a nem látott task 404 minden más előtt (a bejáró-tesztek szerint), utána vendég 403 és
  kikapcsolt workspace 403 `ai_disabled`, végül a jogosultság (bontás: szerkesztő+, 403).
- **Közös napló:** a kvóta-foglalás, a rate limit, a slot és a tartalom nélküli rögzítés az új
  `AssistantLedger`-ben él (az M6.9 `PlanWithAssistant` is ezt használja); `ai_requests.purpose`
  (bővítő, alapérték `plan`, CHECK NOT VALID → VALIDATE). Új állapotok: `summarized`, `inserted`.
- **Bontás:** a modell sémája `subtasks[{title ≤ 200, due_in_days 0–365?, assignee_sub?}] ≤ 20`, szülő
  nélkül — a szerver a megnyitott taskot írja be; a határidő a kérő időzónája szerinti mától számít; a
  projekt tagjai közé nem tartozó felelős kimarad (nem találgatunk).
- **Összefoglaló:** nem tárolódik; az `ai_requests.plan_hash` a `{task_id, summary}` lenyomata, a
  beszúrás csak pontosan ezt fogadja el, egyszer, a kérőtől. A komment a meglévő `Comments::post`-on
  megy (`AssistantComments` kontraktus), csak sima szöveg-csomópontokkal (bekezdés + felsorolás), új
  `comments.ai_assisted` jelöléssel (bővítő oszlop); említés nem lehet benne.
- **Prompt-injection:** az adat `<task_data>` blokkban, `JSON_HEX_TAG`-gel (a `<` és `>` `<` /
  `>`), így a kommentben írt `</task_data>` nem zárhatja le a blokkot (a `JSON_HEX_TAG` az M6.9
  `plan` cél `<workspace_data>` blokkjára is érvényes — szigorítás, más változás ott nincs); célonkénti allowlist (más
  cél toolja „unknown”, nem ad sort); a modell szövege a felületen csak szövegként jelenik meg.
- **Adatminimalizálás:** a szerző megjelenített neve (sub, e-mail, fotó nem); a leírásba / kommentbe írt,
  felismerhető e-mail-cím (Unicode / IDN és a teljes szélességű „＠” is) `[email]`-re cserélve; komment ≤ 2000, leírás ≤ 8000 karakter.
- **Tool-séma korlát:** a strict toolok összesen legfeljebb 24 opcionális paramétert kaphatnak (incidens,
  2026-12-02) — a három cél toolja nem strict; unit-teszt (`AssistantToolSchemaLimitsTest`) őrzi.
