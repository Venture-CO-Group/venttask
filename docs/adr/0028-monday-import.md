# ADR-0028 — monday.com-import

**Státusz:** elfogadva a terv szerint (a tulajdonos, 2026-12-11: mindkét út, `openspout/openspout`, választó
mező színnel, kész-állapot); a *-gal jelölt pontok javaslat szerint megvalósítva, felülírhatók (HUMAN-QUEUE H88)
**Dátum:** 2027-01-01
**Terv:** [M8.1-monday-terv.md](../plans/M8.1-monday-terv.md) · bővíti: ADR-0009, ADR-0010, ADR-0027

## Kontextus

A monday.com-ról átállóknak ugyanaz kell, mint az Asanáról jövőknek: fájlból vagy tokennel, ismételhetően,
visszavonhatóan. Az Excel-export szerkezetét a monday nem dokumentálja; az API negyedévente új verziót kap.

## Döntés

- **Egy import, több forrás.** A futás, a jelentés, az újraimport és a visszavonás közös. A forrást a formátum
  adja: `monday_*` → `external_refs.source = monday`. Az Asana-hivatkozások nem változnak.
- **Fájl (`monday_xlsx`).** Az olvasó a *szerkezetet* ismeri fel, nem a fejléc nyelvét: a csoport neve egy
  egycellás sor, utána a fejléc, és ugyanaz a fejléc nyit minden csoportot; az altaskok sorában az első cella üres.
  Az el nem helyezhető sorokat a jelentés megszámolja, nem nyeljük le. *
- **Oszlopok.** Az Excelben nincs típus: a szerepeket (felelős, állapot, kezdés, határidő, leírás, címkék) az öt
  nyelv szavaiból tippeljük, a varázslóban felülírhatók. A kész-címke névről ismert vagy kiválasztható. Az állapot
  mezőként is megmarad. *
- **Azonosító.** Ha a táblán van „Item ID” oszlop, az; különben a tábla, a szülő és a név hash-e (állapot- vagy
  csoportváltás ugyanaz a task; **átnevezés új taskot ad**). A fájl azonosítói `file:` előtagúak, ezért a fájlos és
  az API-s import nem fésülődik össze. *
- **Több felelős.** Az első párosított személy az elsődleges, a többi mellé kerül (ADR-0027). Újraimportkor az
  itt hozzáadott felelős megmarad. Aki meghívóval jön, csatlakozáskor a többiek mellé kerül
  (`import_pending_assignees.additional`, bővítő migráció).
- **Kész ideje.** A fájlban nincs: az import ideje lesz, és újraimportkor az első marad. *
- **xlsx-olvasó:** `openspout/openspout` **4.33.3+** a 4.x ágon. Az 5.x javított kiadásai PHP 8.4-et kérnek, az
  5.3.0-nak (az utolsó PHP 8.3-as) négy nyitott DoS-figyelmeztetése van, pont feltöltött fájlokra. Csak az
  `XlsxSheet` ismeri.
- **Idegen zip.** A korlátok az éles konténerhez igazodnak (64 MB közös `/tmp`, 384 MB memória): 10 MB fájl,
  48 MB **ténylegesen** kicsomagolt adat (a zip saját méretadata hazudhat, ezért végigolvasva mérjük), 50 000 sor
  az üresekkel együtt, 500 000 cella, 32 MB szöveg. A túl nagy fájl hiba, nem csonkolt import. Az ideiglenes fájlok
  saját mappában élnek, ami mindig törlődik; egy leállított folyamat maradékát a következő olvasás takarítja.

## Az API-út (M8.1.2)

- `https://api.monday.com/v2`, rögzített `API-Version: 2026-10`; a verzióváltás karbantartási tétel.
- `items_page` + `next_items_page`; a cursor 60 percig él, lejárat után a board újraolvasása.
- A `COMPLEXITY_BUDGET_EXHAUSTED` és a 429 után a `retry_in_seconds` / `Retry-After` szerinti várakozás.
- A csatolmány `public_url`-je 1 óráig él: közvetlenül letöltés előtt kérjük. Letöltés csak engedélyezett
  monday-hostról, méretkorláttal, átirányítás követése nélkül.
- A token az ADR-0010 szerint: pecsételve, a futás végén törölve, se logban, se válaszban. Egy futás egy szolgáltatásé
  (`import_runs.api_provider`): az Asana-token nem mehet a mondayhez, és fordítva sem.
- **Kevés, kötegelt hívás**, mert a mondaynél a fiók napi hívásszáma korlátos (ingyenes csomagon 200). Ha elfogy, a
  board sora ezt írja ki, és nem próbálkozunk újra; ha futás közben fogy el, a fájlok kimaradnak, a taskok nem.
- Túl összetett lekérdezésnél kisebb lapokkal próbáljuk újra.
- Egy megszakadt beolvasás a boardot elölről kezdi; maga az import itemenként folytatódik (`external_refs`).
- „Kész ideje” = mikor állították be a kész címkét (ennél pontosabbat a monday nem ad).
- A válasz külön komment, az eredeti első sorát idézve, mert nálunk a kommentek nem ágaznak el.
- A csapat-hozzárendelés kimarad (itt csak személy lehet felelős), a jelentés megszámolja.
- A képletoszlopok kimaradnak (a monday kérésenként legfeljebb ötöt ad), a jelentés megszámolja; a tükrözött oszlop utolsó
  értéke szövegmező.
- A fájlok a taskok mentése után, kötegelt linkkéréssel jönnek; két egymás utáni elutasítás után a futás nem kér többet.
- **Ki választhat:** csak az, aki a tokent megadta (`import_runs.token_sub`); más admin a vázlatot látja, a token
  boardjait nem. A választás auditba kerül. Feltöltött fájlhoz a futás soha nem használ tokent. *
- **Webkérésben nem várunk** a szolgáltatásra: 429 `Retry-After`-rel, hívásonként 10 mp korláttal. Várni csak a job vár.
- **Közös sor:** egy workspace egyszerre egy boardot vagy projektet olvas be, egy futás legfeljebb 50 forrást kap; az
  `import` sor saját kapcsolata 960 mp után adja újra ki a jobot (a jobok 880 mp-ig futhatnak).
- **Méretek:** egy válasz 25 MB, egy pillanatkép 50 MB, egy csatolmány mondayről 50 MB.
- **Személyes adat:** közben elvetett vázlat pillanatképe azonnal törlődik, a lezárt futás minden forrásfájlja a
  visszavonási idő után (`import_sources.pruned_at`); a hibás jobok adatai 7 napig maradnak. Az egy napja nem
  mozduló futást az óránkénti takarítás lezárja, és a tokenjét törli.
- A „multi-level” boardok nem jelennek meg a listában; ezekhez az Excel-út marad.
- Bekapcsolás: `MONDAY_API_LIVE` (alapból ki, Null driver), a tulajdonos billenti (H90); élesben be, 2027-01-01.

## Következmények

- A `/v1` bővül (új formátum, `detection.labels`, `status` és `done` szerep), meglévő mező nem változik.
- Valódi exportminta nélkül a szerkezet feltevés; az első valódi minta a teszt-fixture-t cseréli (H88).

## Elvetett alternatívák

- **openspout 5.3.0 a figyelmeztetések kikapcsolásával:** feltöltött fájlt olvasunk, pont ezt támadják.
- **phpoffice/phpspreadsheet:** a teljes táblát memóriában tartja, és jóval több függőséget hoz.
- **A sor teljes tartalmának hash-e azonosítónak:** minden állapotváltás új taskot adna.
