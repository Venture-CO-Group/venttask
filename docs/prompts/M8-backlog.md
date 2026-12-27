# M8 — Ügynökök, GitHub, események, chat és mobil (BACKLOG-prompt)

> A tulajdonos döntése (2026-12-06). **Backlog-prompt:** nem indul magától. Akkor fut, ha a tulajdonos
> a `PHASE.md`-ben M8-at nyit, vagy csomagot kér belőle. Addig a `BACKLOG.md` „M8” szakasza hivatkozik rá.
>
> Forrás: a Tuff (github.com/usetuff/tuff, v1.4.0) összevetése a ventTaskkal. **A Tuff AGPL-3.0:
> kódot, szöveget, képernyőképet, ikont, spec-szöveget NEM veszünk át, és nem is nézünk bele
> implementációs mintaként.** Csak a funkció-ötlet a forrás; a megoldás a mi stackünkön, a mi
> szabályainkkal, a mi Figmánk szerint készül.
>
> Ez a prompt bővíti a scope-ot, és **kifejezetten felülírja** a CLAUDE.md „Soha ne” listájának
> AI-sorát annyiban, hogy **külső AI-ügynök** (MCP-kliens, runner) a workspace tagjaként dolgozhat.
> A ventTask szervere ettől sem hív LLM-et: az ügynök a saját gépén / a saját előfizetésén fut,
> mi csak API-t és jogosultságot adunk. A `ClaudeAssistant` kontraktus és a `CLAUDE_LIVE` érintetlen.
> A 0. lépésben a CLAUDE.md-t és az ADR-eket ehhez igazítsd.

Olvasd el: `CLAUDE.md`, `PHASE.md`, `BACKLOG.md`, `HUMAN-QUEUE.md`, `docs/venttask-specifikacio.md`,
`docs/venttask-uiux-terv.md`, `docs/venttask-fejlesztesi-terv.md`, `docs/adr/` (különösen 0016, 0020,
0021, 0022, 0023, 0024, 0025), `docs/plans/M7-terv.md`. A tíz nem felülírható szabály és a „Soha ne”
lista érvényes, az előbbi AI-kivételen túl nincs más kivétel.

**CÉL:** a ventTaskban az AI-ügynökök a csapat tagjaiként vesznek fel és végeznek munkát, a kód
(GitHub) és a naptár (események) a taskokhoz kötődik, a projektnek van saját chatje, és a ventTask
offline is olvasható, iOS-en natívan is fut.

---

## 0. lépés — Dokumentumok és fázisterv (első PR, kód nélkül)

1. **Spec és terv frissítése:** `docs/venttask-specifikacio.md` (új fejezetek a lenti csomagokhoz),
   `docs/venttask-fejlesztesi-terv.md` (M8 fázis, DoD), `docs/venttask-uiux-terv.md` (Figma 22. sor
   node-térképe, amint a koordinátor megrajzolta).
2. **ADR-ek (0028-tól):**
   - ügynök-identitás: az ügynök nem ventSSO-felhasználó, hanem workspace-szintű, nem-emberi tag
     (`workspace_agents`), egy ember „gazdával”; hitelesítés ügynök-tokennel (az M7.6 `vtk_`-kulcs
     kiterjesztése `agent` típussal) és/vagy MCP OAuth-tal a ventSSO-n át — döntsd el, indokold;
   - MCP-szerver: transzport (Streamable HTTP a `/mcp` alatt), tool-katalógus, verziózás, rate limit,
     az ügynök **semmit nem törölhet** (minden destruktív tool hiányzik vagy 404);
   - runner: hol él a kód (ebben a repóban, `runner/` önálló npm-csomag), mit futtat, mit tárol;
   - GitHub App: saját App, webhook-aláírás, taskazonosító-séma (projekt-prefix + sorszám) és a meglévő
     taskok visszamenőleges számozása;
   - események és ismétlés (RRULE, időzóna, egész napos), emlékeztető-ütemezés;
   - chat-modell: csatorna / DM / thread a meglévő Collaboration modulban vagy új `Chat` modulban
     (17. modul?) — a CLAUDE.md modullistáját ehhez frissítsd;
   - offline olvasás: mit cache-el a service worker és az IndexedDB, mikor törli;
   - iOS-app technológia (lásd M8.17) — itt csak az opciók, a döntés a tulajdonosé.
3. **Figma:** a 22. sort („M8”) a koordinátor rajzolja. Amíg nincs kész, a felület a spec szerint
   épül a meglévő komponensekből, és vizuális kérdésben megállsz (lásd „Állj meg”).
4. **Fázis-PLAN** a `PHASE.md`-ben: csomagsorrend, sémaváltozások (mind bővítő), cross-repo PR-ek
   (ventSSO, ventMail, venture-design), új HUMAN-QUEUE-tételek (H85-től). **Itt állj meg, és várd meg
   a jóváhagyást.** Utána a csomagok külön jóváhagyás nélkül futnak, a lenti „Állj meg” pontokat kivéve.

Munkamódszer csomagonként: „teszt előbb” → kis lépések → `make check` → `venture-reviewer` (más
kontextus). `venture-security` 2. reviewer kell minden csomagnál, amely tokent, nyilvános végpontot,
külső webhookot, ügynök-jogosultságot, fájl-feldolgozást vagy offline tárolást érint (gyakorlatilag
M8.1–M8.5, M8.7, M8.8, M8.10, M8.13, és az M8.19 sidebar-sorrend táblája). PR csomagonként, `feat/m8.<n>-<név>` ág. Öt nyelv, UndoToken,
hibatoast, If-Match — mint eddig.

---

## M8.1 — Ügynökök és MCP-szerver (tétel: 1)

- **Ügynök mint tag:**
  - `workspace_agents` (RLS);
  - név, avatar, gazda (ember), állapot (aktív / szüneteltetve / visszavonva);
  - az ügynök felelős lehet, @-említhető, a People-listán „Agent” jelvénnyel látszik;
  - jogai a gazdájáéinál soha nem bővebbek, és a gazda szűkítheti őket projektenként.
- **Hitelesítés:**
  - ügynök-token, `vtk_agent_…` előtaggal, az M7.6 kulcskezelésével (hash tárolva, egyszer látható,
    visszavonható, lejárat);
  - kliensenként külön token, a token neve a kliens (Claude Code, Cursor, …);
  - titkot logba nem írunk.
- **MCP-szerver** (`/mcp`, Streamable HTTP; az `Api` modulban vagy saját modulban, az ADR szerint):
  - **olvasás:** projektek, a projekt (listák, címkék), taskok (szűrés, my_tasks), task részletei
    (leírás Markdownként, kommentek, altaskok, mellékletek listája), doksik, aktivitás, emberek;
  - **írás:** task létrehozása / módosítása (If-Match), altask, komment, státusz, címke, felelős
    (csak a projekt tagjai közül), időbejegyzés, doksi létrehozása / szerkesztése (részleges csere
    úgy, hogy közben más gépelése ne vesszen el), poszt, „kérdés az embernek” (M8.2);
  - **nincs törlés:** semmilyen törlő vagy visszavonhatatlan tool nincs, a tag-hozzáadás sem;
  - minden tool válasza a meglévő Policy-ken megy át: privát projekt / task ugyanúgy 404;
  - minden írás Activity-sort kap „ügynök X, gazda Y nevében” formában;
  - rate limit tokenenként és workspace-enként;
  - a felhasználói tartalom a tool-válaszban egyértelműen tartalomként jelölt (prompt-injection
    tudatosság az ügynök oldalán) — ezt a tool-leírásokban is mondd ki.
- **Felület:**
  - Workspace-beállítások → Ügynökök: lista, „Ügynök hozzáadása”, token kiadása (egyszer látható);
  - kapcsolódási útmutató Claude Code-hoz, Claude Desktophoz, Cursorhoz és általános MCP-klienshez,
    másolható konfigurációval;
  - szüneteltetés, visszavonás.
- **Entitlement:** Null-billingben minden workspace megkapja; a csomaghoz kötés később (M5.1).
- **Tesztek:**
  - tool-szintű kontrakt-teszt minden toolra;
  - RLS-teszt (más workspace taskja 404);
  - „nincs törlés” architektúra-teszt (a katalógusban nincs destruktív tool);
  - a jogok soha nem bővebbek a gazdáénál.

## M8.2 — „Needs you”: kérdés választható opciókkal (tétel: 2)

- Az ügynök kérdezhet a taskon (MCP tool `ask_human`):
  - kérdés, 2–6 opció, egy ajánlott, opcionális „egyéb” szabad szöveggel;
  - címzett: a task felelőse, a gazda, vagy kiválasztott tag.
- A kérdés a task idővonalán kártyaként jelenik meg, és az Inboxban új **„Needs you”** fülön.
  Értesítés: Inbox + böngésző-push + digest, az M6.7-es eseménymátrix bővítésével (új eseménytípus).
- Válasz: kattintás egy opcióra vagy szöveg. A válasz kiolvasható a `get_answer` toollal, és
  webhook / runner-ébresztés (M8.4) indul.
- A kérdés lejárhat, és az ügynök visszavonhatja. Megválaszolás után csak olvasható, ki és mikor
  válaszolt.

## M8.3 — Ügynök-beállítások, statisztika, utasítás-doksi (tétel: 4)

- **Ügynök-oldal három füllel:** Áttekintés, Beállítások, Képességek.
- **Kitől fogad munkát:** csak a gazdától / kiválasztott emberektől / a projekt minden tagjától.
  - Minden munkaadási út ezt kérdezi, egy helyen (egy Policy-metódus):
    kiosztás, @-említés, válasz, ismétlődő task következő példánya, másolás, lista-hozzárendelés.
- **Futtatási beállítások a runnernek (M8.4):**
  - melyik CLI (Claude Code, Codex, Cursor, egyéb);
  - modell, „gondolkodási szint”;
  - egyszerre hány taskot vesz fel.
- **Lista ügynöknek:** a projekt egy listája egy ügynökhöz rendelhető; az oda kerülő taskot az ügynök
  automatikusan felveszi.
- **Utasítás az ügynököknek:** a projekt egy doksija megjelölhető így (projektenként legfeljebb
  egy). Az MCP `instructions_for_agents` tool ezt adja vissza.
- **Statisztika:** ezen a héten / hónapban felvett és lezárt taskok, kérdések, átlagos átfutás,
  rögzített idő. Ha a kliens jelenti, a költség is (`record_spend`, csak tájékoztató szám).
- **„Most ezen dolgozik”** állapot: legfeljebb egy sor ügynökönként, 3 perc után elavul. Csak az
  látja, aki a taskot is láthatja.

## M8.4 — Helyi runner (tétel: 3)

- **Önálló npm-csomag ebben a repóban:** `runner/`, a publikálás HUMAN-QUEUE. Indítás:
  `VENTTASK_AGENT_TOKEN=vtk_agent_… npx @venture/venttask-runner --server https://task.ventureco.app`
  abban a mappában, ahol dolgoznia kell.
- **Működés:**
  - kiosztásra, említésre és „Needs you” válaszra a runner (websocket vagy long-poll, ADR szerint)
    egy friss CLI-folyamatot indít (Claude Code, Codex, Cursor), az ügynök tokenjével;
  - így minden az ügynök nevében íródik, sosem az ember nevében;
  - a CLI MCP-n éri el a ventTaskot.
- **A taskon a futás lépésenként látszik** a leírás alatt: indult, gondolkodik, tool-hívás, kész /
  hiba. Van Stop gomb; a Stop a runnernek szól, az leállítja a folyamatot. A szobában jelzés: „X
  dolgozik”.
- **A runner titkot nem ír a taskra.** A futási naplóból csak összefoglaló kerül fel, nyers
  kimenet nem.
- A konkurencia-korlát (M8.3) és a „kitől fogad munkát” a szerveren érvényesül, nem a runnerben.
- **Tesztek:** a runner protokoll-tesztje egy hamis CLI-vel; szerveroldali kontrakt (ébresztés, Stop,
  állapot-frissítés, elavulás).

## M8.5 — GitHub-integráció (tétel: 5)

- **Saját GitHub App** (a létrehozása, a privát kulcs és a webhook-titok HUMAN-QUEUE).
  `GitHubClient` kontraktus Null-driverrel, `GITHUB_LIVE` flaggel — csak ember billenti át.
- **Taskazonosító:**
  - a projekt prefixe (pl. `WEB`) és sorszám: `WEB-12`;
  - a prefix a projekt-beállításokban szerkeszthető, workspace-en belül egyedi;
  - a meglévő taskok visszamenőleg kapnak számot egy bővítő migrációval és egy jobbal;
  - a régi URL-ek tovább működnek;
  - a ⌘K az azonosítóra is keres.
- **Repó a projekthez:** projekt-beállítások → GitHub → repó kiválasztása (workspace-admin telepíti
  az Appot).
- **PR / branch / commit:**
  - ha megnevezi a taskot, megjelenik a taskon, a review- és a CI-állapottal;
  - nyitott PR → a task a beállított státuszba lép;
  - merge `Fixes WEB-12` / `Closes WEB-12` esetén → Kész;
  - a leképezés projektenként állítható.
- **Issue-szinkron (kétirányú, kapcsolható):** cím, leírás, állapot, címkék és felelős leképezése;
  idempotens (`external_refs`); ütközésnél a később módosított nyer, és Activity-sor készül róla.
- **Biztonság:**
  - webhook HMAC-ellenőrzés, újrajátszás elleni védelem;
  - installációnkénti token rövid életű és titkosítva tárolt (`SecretSealer`, `kid`);
  - privát repó adata csak a projekt tagjainak látszik.

## M8.6 — Események a naptárban (tétel: 6)

- **Esemény a projektben:**
  - név, kezdet és vége vagy egész napos, időzóna;
  - ismétlés (RRULE, a kivételekkel); egy ismétlődő esemény rövidebb legyen, mint az ismétlési
    köz;
  - résztvevők (tagok), join-link, jegyzet (Tiptap).
- **Naptár nézet:**
  - eseményrajzolás napokra húzva és „+” gombbal;
  - áthúzás másik napra, ⌘Z visszavon;
  - szűrő: taskok / események / mindkettő;
  - a My Day naptárában a saját taskjaim és az eseményeim minden projektből.
- **Értesítés:** a résztvevők értesítést kapnak, ha hozzáadják őket, ha az esemény mozog vagy
  elmarad. Egymás utáni módosítások egy értesítésbe vonódnak össze.
- **Emlékeztető:**
  - alapból 10 perccel előtte; választható: kezdéskor, 5 / 30 perc, 1 óra, 1 nap, nincs;
  - egész napos eseménynél 9:00-kor a saját időzónában;
  - minden ismétlés egyszer;
  - a böngésző-értesítésen „Csatlakozás” gomb van;
  - a join-link nem kerül olyan pushba, amely Apple- vagy Google-szerveren megy át.
- **A meglévő ICS-feed** (M6.8 I1) az eseményeket is tartalmazza.
- **MCP:** `create_event`, `read_event`, `update_event` (törlés nincs).
- **Korlátok:** a dátum ±25 éven belül, a join-link csak `https://`, a változás Activity-sort kap.

## M8.7 — Doksik nyilvános linken, letöltés, Mermaid és LaTeX (tételek: 9, 10)

- **Nyilvános doksi-link** az ADR-0023 (board-link) mintájára:
  - csak olvasható, visszavonható, opcionális lejárattal;
  - a token maga a jog;
  - csak az adott doksit és a benne hivatkozott, `clean` állapotú képeket adja, 1 órás aláírt
    linkkel;
  - semmi más nem szivárog a workspace-ből (név, tagok, más doksik);
  - `noindex`, rate limit.
- **Doksi letöltése** Markdown, PDF és HTML formátumban, a doksi ··· menüjéből és a Files sorából.
- **A PDF a böngészőből készül, nem a szerveren:**
  - nyomtatási stíluslapos tiszta oldal nyílik, amely meghívja a böngésző nyomtatás-dialógusát,
    ott van a „Mentés PDF-ként”;
  - nincs szerveroldali renderelő-függőség, és a PDF pontosan azt mutatja, amit a képernyő;
  - doksinál: cím, szerző, verzió, törzs;
  - tasknál (task ··· → „Export PDF”): azonosító és cím, a tények sora, leírás, altaskok, kommentek.
- Nyers HTML-t nem tárolunk.
- **Mermaid** kódblokk (` ```mermaid `):
  - a blokk elhagyása után diagramként jelenik meg, kattintásra szerkeszthető;
  - kliensoldali render, `securityLevel: 'strict'`, HTML-címke tiltva;
  - hibás forrásnál a kód látszik, hibajelzéssel.
- **LaTeX:**
  - `$…$` sorban, blokk `$$`-ből vagy `/formula`-ból;
  - KaTeX `trust: false`, makró-korláttal.
- Mindkettő Tiptap-csomópont az allowlistben (a „Soha ne” nyers HTML-tilalma marad). Működik
  doksiban, leírásban, posztban és kommentben.

## M8.8 — Melléklet-előnézet és szöveg az ügynököknek (tétel: 11)

- **Előnézet csak `clean` állapotú fájlra** (9. szabály):
  - CSV és XLSX: táblázat, az első N sor, lapváltóval;
  - DOCX: szöveg és alapformázás, biztonságos JSON-ra konvertálva, nem HTML-ként;
  - Markdown: renderelve, az allowlisten át.
- A konverzió queue-jobban fut, időkorláttal és méretkorláttal. Az eredmény a fájl mellett
  tárolódik, az eredetivel együtt törlődik.
- **Az ügynök (MCP `read_file`)** megkapja a PDF szövegét és a táblázat lapjait, ugyanazzal a
  jogosultsággal, mint a fájl letöltése.
- **Tesztek:** zip-bomba, túl nagy fájl, makrós XLSX (a makró soha nem fut), hibás kódolású CSV.

## M8.9 — Listából taskok (tétel: 12)

- **Ejtés:** Markdown- vagy szövegfájl, vagy beillesztett lista ejtése a projekt listájára.
- **Előnézet-dialógus:**
  - a behúzott sorokból altask lesz;
  - a `- [ ]` / `- [x]` állapotot átveszi;
  - a sorvégi `@név`, `#címke`, `!prioritás` és dátum a QuickAddParserrel értelmeződik.
- Létrehozás után **egy** UndoToken a teljes köteget visszavonja.
- **Doksiból is:** a doksi ··· menüjében „Taskok ebből a listából”; MCP `tasks_from_doc`.
- **Korlát:** legfeljebb 500 sor egyszerre; e fölött darabolni kell.

## M8.10 — Offline olvasás, értesítés olvasatlanra (tételek: 14, 15)

- **Offline olvasás** (csak olvasás, írás-sor NINCS):
  - a service worker tárolja az app shellt és a build hash-elt fájljait;
  - az utolsó API-válaszok IndexedDB-be kerülnek `<user>:<workspace>` kulcs alatt;
  - kapcsolat nélkül az utoljára betöltött adat látszik, a fejlécben „Offline” jelzéssel;
  - az írási kísérlet ugyanúgy hibatoastot ad, mint a szerver elutasításakor (6. szabály).
- **Kötelező törlés:**
  - kijelentkezéskor, workspace-ből kilépéskor és fióktörléskor minden offline adat törlődik;
  - privát projekt adata csak annak az eszközén marad meg, aki látja.
  - Ezt a security-review külön nézze.
- Az `/api`, `/auth` és a websocket útvonalakat a service worker soha nem cache-eli (az M6.7
  szabálya marad).
- **Értesítés olvasatlanra:** az Inbox során a menüből és az `U` billentyűvel; a számláló frissül;
  több kijelölt sorra is működik.

## M8.11 — Chat: csatornák, DM, thread (tétel: 16)

- **A modell az ADR szerint** (Collaboration bővítés vagy `Chat` modul). Realtime a Reverben, RLS,
  cursor-lapozás.
- **Csatornák és DM-ek:**
  - a projektnek csatornái vannak (alapból egy `általános`), saját hozzáférési körrel; a privát
    projekt csatornája privát;
  - közvetlen üzenet bárkinek a workspace-ben, csoportos DM legfeljebb 8 főig.
- **Üzenetek:**
  - thread, @-említés (ember és ügynök), reakció, szerkesztés és törlés (UndoToken);
  - csatolmány a Files-on át (az M6.6 döntése).
- **Taskokkal:**
  - üzenetből task, a task linkel vissza az üzenetre;
  - a taskra hivatkozó üzenetben a task kártyaként jelenik meg, élő státusszal;
  - a chat megnyitható a board mellett, oldalpanelként.
- **Keresés:** az üzenetek a ⌘K-ban is kereshetők (Meilisearch, jogosultság-szűréssel).
- **Teljesítménycél:** egy 100 000 üzenetes csatorna 200 ms alatt nyílik (lásd M8.16).
- A Vurellel nem integrál, és nem helyettesíti; a ventTask chat projekt-kontextusú. Ezt a spec
  mondja ki.

## M8.12 — Chat-extrák: ütemezés, némítás, emlékeztető (tétel: 17)

- **Ütemezett üzenet:** holnap 9:00, hétfő 9:00 vagy egyéni időpont, a felhasználó időzónájában.
  Szerkeszthető és visszavonható a küldés előtt. Az ütemezés gomb a Küldés előtt áll.
- **Szoba némítása egy időre:** 1 órára, holnapig, hétfőig, vagy amíg vissza nem kapcsolom. Némítva
  csak az @-említés és a DM értesít.
- **„Emlékeztess”** üzeneten és posztban: 20 perc múlva, ma később, holnap, jövő héten, vagy egyéni
  időpont. Az emlékeztető Inbox-elemként és pushként érkezik.

## M8.13 — Bejövő webhook egy csatornába (tétel: 18)

- A csatorna beállításaiban webhook készíthető, listázható, cserélhető és törölhető
  (`hook.manage` jog). Tokennel nem kezelhető.
- `POST /hooks/channels/{id}/{secret}` Slack-kompatibilis JSON-t fogad (`text`, `blocks`
  alaphalmaz). Az üzenet a webhook nevében jelenik meg, és jelzi, ki hozta létre a webhookot.
- **Védelem:**
  - a titok hash-elve tárolódik;
  - rate limit;
  - méretkorlát;
  - a Markdown az allowlisten megy át, nyers HTML nincs;
  - rossz vagy visszavont titok → 404.

## M8.14 — „Seen by” és piszkozat-poszt (tétel: 19)

- **„Seen by”** a poszt alatt: azoknak az arca, akik megnyitották, és akik még nem. Csak a projekt
  tagjai láthatják. Az olvasottság a megnyitás pillanata, nem a görgetésé.
- **Piszkozat-poszt:** csak a szerzője látja. Közzétételkor a közzététel ideje lesz a dátuma, és
  csak akkor küld értesítést.

## M8.15 — Projekteszközök be / ki és saját sorrend (tétel: 20)

- A projekt eszközei (Lista, Board, Táblázat, Timeline, Naptár, Messages / Chat, Docs, Files, Forms,
  Proofing, Workload) projektenként kapcsolhatók. A sorrend húzással állítható, mindenkinek
  ugyanaz. Az 1…9 billentyűk ezt a sorrendet követik.
- A jogot a projekt-beállítások jog adja. Új projektnél az alapértelmezett halmaz a projekt-varázslóban
  választható.
- Kikapcsolt eszköz adata megmarad, csak nem látszik; az útvonala 404. Visszakapcsolva minden
  visszajön.

## M8.16 — Teljesítménybüdzsé (tétel: 21)

- **Seed-parancs:** 10 000 task egy projektben, 100 000 üzenet egy csatornában, 1 000 tag.
- **CI-teszt** (külön job, nem a `make check`):
  - projekt-megnyitás (lista és board első oldala) < 200 ms szerveridő, p95;
  - csatorna-megnyitás < 200 ms;
  - ⌘K < 150 ms;
  - My Day < 200 ms.
- Regresszió esetén a CI piros. Az eredmény a PR-kommentben táblázatként jelenik meg.
- Ahol nem fér bele: index, lapozás, N+1-javítás. Az RLS marad, nem kerüljük meg.

## M8.17 — Natív iOS-app (tétel: 22)

- **Állj meg technológia-döntésre** (ADR, a tulajdonos választ):
  - (A) Capacitor-héj a meglévő webapp köré, natív pusht (APNs) és megosztás-bővítményt adva;
  - (B) Flutter, a Vurel mintájára;
  - (C) React Native / Expo, a Clave mintájára.
  - A javaslatot költséggel és kockázattal együtt add meg.
- **MVP:**
  - bejelentkezés ventSSO-val (PKCE, rendszer-böngésző);
  - My Day, Inbox, task-panel, gyors-hozzáadás, chat;
  - natív push (a backlogban lévő „mobil natív push” ide kerül);
  - offline olvasás (M8.10).
- App Store-fiók, tanúsítványok és az APNs-kulcs: HUMAN-QUEUE. Beküldést csak ember végez.

## M8.18 — UX-polish I: viselkedés (a tulajdonos döntése, 2026-12-06)

A Tuff `docs/specs` UX-döntéseiből vett **elvek**. Szöveget és kódot nem veszünk át. A kinézetet a
Venture design és a Figma 22. sor adja.

1. **Billentyű a kurzor alatti soron** (Lista, Táblázat, My Day, Inbox):
   - `x` kijelöl / levesz, `s` státusz, `p` prioritás, `a` felelős, `Enter` megnyit;
   - a betű **csak a sor meglévő menüjét nyitja**, magától nem cselekszik; a menüben számmal lehet
     választani;
   - a `?` lista és a Beállítások → Billentyűparancsok frissül.
2. **Több sor egyszerre:**
   - kijelölés `x`-szel, ⌘/Ctrl-kattintással, Shift-kattintással tartományra; Esc leteszi;
   - a tömeges sáv a szűrő- / chip-sáv **helyére** kerül, ugyanakkora magasságban, nem úszik a
     lista fölött;
   - műveletek: lista, felelős, prioritás, címke, határidő, törlés (UndoToken, egy token a
     kötegre);
   - a meglévő bulk végpontot használja.
3. **Az ablak címe:**
   - projektben `Projekt › Eszköz`, nyitott tasknál `WEB-12 Task címe`, szobánál `# csatorna`;
   - terméknév nincs a végén;
   - a favicon projekten belül a projekt jele, máshol a ventTask jele;
   - egy store írja, a nyitott task nyer.
4. **Egységes eszközsáv minden fülön:**
   - bal oldalt az eszköz neve és egy kerek „+” arra, amit az eszköz létrehoz; jobb oldalt a
     nézetbeállítások és a másodlagos műveletek;
   - Lista, Board, Táblázat, Timeline, Naptár, Docs, Files, Forms, Proofing, Messages / Chat,
     Activity és Beállítások ugyanígy;
   - a sáv az adat előtt rajzolódik ki.
5. **„Nincs ilyen” ≠ „nem érjük el”:**
   - 404 → „Nincs ilyen” állapot; hálózati hiba / 5xx / timeout → „Most nem érjük el” automatikus
     újrapróbálással;
   - negatív választ nem cache-elünk.
6. **Az olvasás megvárja az ugyanabból az ablakból indított, még futó írást.** Így nem hiányzik a
   létrehozott elem frissítésig. A saját visszhang kiszűrése ezt nem írhatja felül. Teszt:
   üzenetből task, majd azonnal Lista fül → a task ott van.
7. **Inbox-panel:**
   - megnyitáskor olvasottá teszi az elemeket, de a megnyitáskor új elemek kiemelése a panel
     bezárásáig megmarad;
   - a panel előbb olvas, aztán jelöl, így nem jelöl olvasottnak olyat, ami még nem látszott;
   - együtt az M8.10 „olvasatlanra” funkcióval.
8. **Fájlejtés a teljes felületre** (task, doksi, poszt, chat):
   - a teljes panel a célterület, és látható kiemelést kap, amíg a fájlt húzzák;
   - a fájl oda kerül, ahová ejtették, nem a kurzor korábbi helyére;
   - az ablakon mellédobott fájl **soha nem navigál el** (globális `dragover` / `drop` védelem),
     így félig írt szöveg nem vész el.

## M8.19 — UX-polish II: elrendezés, keresés, együttműködés

**Elrendezés**
1. **Task-képernyő egy oszlopban,** olvasási szélességben (kb. 660 px, egy design-token értékként,
   a venture-design-ben kérve, nem saját tokenként):
   - a cím alatt egy sor a tényekkel (azonosító, lista, felelős, határidő, címkék);
   - alatta leírás, altaskok és blokkolók, GitHub-kártya, runner-futások, kommentek,
     mellékletek, idő;
   - minden blokk az oszlop teljes szélességét veszi fel, egy jobb széllel; a széles táblázat a
     saját blokkjában görget;
   - a doksi és a poszt ugyanebben az oszlopban áll.
2. **Egy töréspont, 1024 px.** Alatta a sidebar fiók lesz, gombbal nyílik a munka fölött, és
   választás után bezárul; a projekt eszközei fülsorként jelennek meg a munka fölött. Ugyanaz a
   sidebar, nincs külön mobil navigáció.
3. **Összecsukott sidebar:**
   - 150 px alá húzva 56 px-es ikonsávra pattan; onnan 100 px-nél többet visszahúzva visszajön;
   - köztes szélesség nincs;
   - a szélesség a gépen tárolódik (ez a B3-javítás finomítása).
4. **A sidebar listái a magassághoz igazodnak:**
   - annyi elem látszik, amennyi kifér;
   - ha a projektek és a chatek együtt nem férnek ki, mindkettő legalább 8 elemet kap, a projektek
     legfeljebb a felét;
   - a megnyitott projekt / szoba soha nem kerül a „még n” mögé.
   - **Saját húzott sorrend** projektekre és szobákra, a szerveren tárolva felhasználónként és
     workspace-enként (bővítő tábla, RLS), így minden eszközön ugyanaz;
   - a fix elemek (My Day, Inbox, Members, Settings) nem húzhatók.
   - **Szoba elrejtése:** jobb klikk → Elrejtés, vagy behúzás a „Rejtett” csoportba. Ha más ír
     bele, a szoba visszajön a lista elejére.
5. **Azonnali keret betöltéskor:**
   - a szerver által küldött HTML a JS előtt kirajzolja a sidebar és a munkaterület üres lapjait;
   - a mentett szélességekből és abból dolgozik, hogy a cím projektet nevez-e meg;
   - skeleton-csíkok nélkül, „Loading…” felirat nélkül.

**Keresés és navigáció**
6. **A ⌘K üresen** az utolsó 3 olyan keresést mutatja, amely valahova vezetett, és az utolsó 5
   megnyitott helyet, típuscímkével (Projekt, Task, Doksi, Chat, Ember, Képernyő):
   - felhasználónként és workspace-enként tárolva;
   - törölt helyet nem kínál;
   - a meglévő „legutóbbi” (M7.2) erre épül.
7. **„Keresés ezen a képernyőn” nagyító** a chat-szoba, a Docs és az Activity sávjában:
   - csak az adott képernyő tartalmát szűri, globális keresést nem indít;
   - Esc üríti és bezárja.

**Együttműködés**
8. **Személykártya:**
   - avatarra vagy névre kattintva nyílik (chat, komment, Activity, People); asztalon popover,
     telefonon sheet;
   - tartalma: nagy kép, név, beosztás, időzóna és helyi idő, az e-mail (csak a workspace
     tagjainak);
   - a közös projektekben lévő taskjai állapottal (jogosultság-szűrve), „Üzenet” gomb (M8.11);
   - ügynöknél: gazda, állapot, „most ezen dolgozik”.
9. **Jelenlét három állapottal: itt / távol / ne zavarj.**
   - `seen_at` az **aktivitásból** frissül (látható fül, percenként), nem a socket nyitva
     tartásából;
   - 5 perc után automatikusan távol; a „ne zavarj” kézzel állítható;
   - egy SQL-függvény számolja, egy küszöbbel;
   - a „ne zavarj” alatt push nem megy, az Inbox gyűjt.
10. **Halk hangjelzés említésre, DM-re és „Needs you” kérdésre:**
    - Web Audióval generálva, hangfájl nélkül, legfeljebb másodpercenként egyszer;
    - nem szól a saját üzenetre, sem az előtérben lévő, éppen nyitott szobára;
    - a személyes beállításokban kikapcsolható; `prefers-reduced-motion`-től független kapcsoló.
11. **Kommentthread egy szint mélyen:**
    - a válaszra adott válasz ugyanahhoz a kommenthez kerül (a szerver gondoskodik róla);
    - egy thread egy kártya, alatta egy válaszsor;
    - a törölt kommenthez tartozó válaszok önálló threadként megmaradnak.
12. **Teljes emoji-választó kereséssel:**
    - a keresés a CLDR-kulcsszavakra megy, mind az öt nyelvünkön, és az angol név minden nyelven
      működik;
    - a legutóbbiak elöl;
    - ugyanaz a választó szolgálja a reakciót és a szerkesztősort;
    - a szerver minden olyan emojit elfogad, amit a választó kínál.
13. **Projektek oldal három csoporttal:** aktív, archivált, lomtár.
    - Soronként: jel és név, a tények szürkén, a műveletek hoverre.
    - „Projekt elhagyása” a ··· menüben, archiválás és lomtárba helyezés jogosultság szerint.

Mindkét UX-csomag (M8.18, M8.19) e2e-tesztet kap (Playwright) a billentyűkre, a kijelölésre, a
fájlejtésre, a töréspontra és az ablakcímre. A vizuális részhez a Figma 22. sor kell, ha hiányzik:
„Állj meg”.

## M8.20 — Fázis-review, e2e, spec-sync, deploy

- Teljes e2e (Playwright): ügynök → task felvétele → kérdés → válasz → kész; GitHub PR → Kész; esemény
  emlékeztető; nyilvános doksi; offline olvasás; chat ütemezés.
- Spec, terv és Figma node-térkép szinkron. Deploy csomagonként a review után, az éles flagek
  változatlanok.

---

## TESZT ELŐBB (minden csomagra)

- Kontrakt-teszt minden új végpontra és MCP-toolra, jogosultsági mátrixszal (tag, admin, vendég,
  ügynök, más workspace → 404).
- RLS-teszt minden új táblára valódi PostgreSQL-en.
- Nyilvános végpontra (doksi-link, bejövő webhook, GitHub-webhook): rossz token 404, rate limit,
  méretkorlát, újrajátszás.
- Időzóna- és DST-teszt az eseményekre, az emlékeztetőkre és az ütemezett üzenetekre.
- i18n: minden új kulcs öt nyelven.

## TILOS

- Kódot, szöveget, képet vagy spec-szöveget átvenni a Tuffból (AGPL).
- Az ügynöknek törlő, tag-hozzáadó vagy jogosultság-bővítő toolt adni.
- A ventTask szerveréből LLM-et hívni az M6.9 / M7.12 kereten kívül.
- `*_LIVE` flaget (`GITHUB_LIVE`, `CLAUDE_LIVE`, push, ventMail) átbillenteni.
- Írási sort (offline queue) építeni.
- Join-linket, task-tartalmat vagy titkot pushba, logba vagy runner-naplóba tenni.
- Nyers HTML-t tárolni vagy renderelni (Mermaid / KaTeX / DOCX-előnézet sem kivétel).

## Állj meg és kérdezz

- A 0. lépés PLAN-ja után.
- Az ügynök-identitás ADR-je után, ha a ventSSO-t módosítani kellene.
- Ha a Figma 22. sor hiányzik, és vizuális döntés kell.
- A GitHub issue-szinkron ütközési szabálya előtt, ha a „később módosított nyer” nem elég.
- Az M8.17 technológia-döntése előtt.
- Ha bármelyik csomag sémaváltozása nem bővítő.

## Definition of Done (M8)

- Minden csomag merge-elve, `make check` zöld, a teljesítménybüdzsé-job zöld.
- `venture-reviewer` + `venture-security` jóváhagyás a jelölt csomagokon.
- Spec, terv, ADR-ek, Figma node-térkép, `PHASE.md`, `BACKLOG.md`, `HUMAN-QUEUE.md` friss.
- Élesítve, health zöld, az új flagek alapból ki, a bekapcsolás a tulajdonosé.
