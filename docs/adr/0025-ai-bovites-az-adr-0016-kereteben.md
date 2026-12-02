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
