# BACKLOG

A csomagok sorrendje kötött. Részletes promptok: `docs/venttask-fejlesztesi-terv.md` 7–11. fejezet.
Egy csomag csak akkor indul, ha a `PHASE.md`-ben az előző fázis DoD-ja teljesült.

## M1 — A mag
| # | Csomag | Figma | Gate |
|---|---|---|---|
| M1.1 | Projektek, szekciók, taskok, `project_tasks`, tört indexű `position`, lomtár | — | venture-reviewer |
| M1.2 | Lista és Board (húzás, tömeges sáv, WIP, szűrő/rendezés) | 113:1488, 113:2009, 113:2662, 113:3350 | Playwright |
| M1.3 | Task-panel, választók | 114:3248, 114:5098 | Playwright |
| M1.4 | Saját napom (átívelő), gyors felvétel, QuickAddParser öt nyelven | 112:736, 112:1686, 112:1916 | venture-security (átívelő izoláció) |
| M1.5 | UndoToken mindenhol, Reverb, jelenlét, offline sor | 121:9510 | venture-reviewer |

## M2 — Együttműködés
| # | Csomag | Figma |
|---|---|---|
| M2.1 | Kommentek, említés, reakció, aktivitás (Tiptap JSON allowlist) | 114:4199 |
| M2.2 | Fájlok: WasabiS3Storage, presigned multipart, MalwareScanner, kvóta | 115:4229 |
| M2.3 | Értesítések, átívelő Inbox, beállítások | 112:2959, 117:8741 |
| M2.4 | ventMail-sablonok öt nyelven | 122:12242, 122:12267, 122:12317 |
| M2.5 | Meilisearch, ⌘K (this / all workspaces) | 112:2417 |

## M3 — Csapat és szerkezet
| # | Csomag | Figma |
|---|---|---|
| M3.1 | Tagok, meghívók, meghívó-link, eltávolítás, tulajdon átadása | 116:6744–116:8766, 119:8841 |
| M3.2 | RoleMatrixTest teljes kitöltése, vendég-korlátozás | 116:8058, 119:9235 |
| M3.3 | Projektbeállítások, archiválás | 115:5565–115:6271, 116:5388 |
| M3.4 | Egyedi mezők (7 típus), címkék | 115:6271, 116:6362 |
| M3.5 | Ismétlődés (RRULE-részhalmaz), függőség | 114:5098 |
| M3.6 | Naptár (havi, heti, ütemezetlen) | 113:4120, 113:4567 |
| M3.7 | Lomtár felület | 116:5931 |
| M3.8 | Pozíciókulcsok háttér-újrakulcsolása (ADR-0004): ugyanarra a helyre ismételt beszúrásnál a tört rész nő — job, ami a 200 karakternél hosszabb kulcsú listákat sorrendtartóan újraszámozza | — |

## M4 — Asana-import és export
| # | Csomag | Figma |
|---|---|---|
| M4.1 | Importer-interfész, AsanaFileImporter (CSV + JSON), GenericCsv | 118:7908–118:8610 |
| M4.2 | Ember- és mező-megfeleltetés, opciók, futás, jelentés, visszavonás | 118:8610–118:9633 |
| M4.3 | AsanaApiImporter (kommentek, csatolmányok, követők, függőségek), token-kezelés | 118:7908 |
| M4.4 | Export: projekt CSV/JSON, workspace-archívum | 118:9968 |

## M5 — SaaS-élesítés
| # | Csomag | Figma |
|---|---|---|
| M5.3 | Onboarding | 119:8795–119:9133, 115:5199 |
| M5.4 | Mobil és PWA | 122:11405–122:12114 |
| M5.5 | Állapot- és hibaoldalak | 121:9510–121:10592 |
| M5.6 | A11y, teljesítmény, biztonság, mentés | — |
| M5.7 | Család: ventHub read API, ventCookie, ventSec audit | — |
| M5.8 | Átállás: Venture Asana-fiókok kiváltása | — |
| M5.9 | Marketing landing belépési övezettel | 124:12012, 125:12347, 125:12493 |

## Backlog (a tulajdonos döntése, 2026-11-28 — a v1 nélkülük indul)

| # | Csomag | Figma |
|---|---|---|
| M5.1 | Billing (ventPay), entitlementek, webhook — **kód kész a Null-driver mögött (2026-12-13, `feat/m5-1-ventpay-billing`); élesítés: HUMAN-QUEUE H6** | 117:6997 |
| M5.2 | Limitek, lefelé váltás; a csomagleírások (`billing.planBody`) a backendtől / ventPay-ből, ne felületi szövegből (M5.1 review NIT) | 117:7887 |
| — | Riasztás a beragadt workspace-purge-re (`purge_started_at` > 1 nap, `purged_at` üres; H72 (15)) | — |
| — | Törölt workspace exportja fájlokkal (ZIP) — most csak JSON-archívum, a mellékletek visszaállítás után tölthetők le (a tulajdonos döntése, 2026-12-02; H72 (3)) | — |
| — | Kész-ünneplés: ha egy task készre vált, egy rövid animált figura ugrik fel (vidra, láma vagy golden retriever, véletlenszerűen). A személyes beállításokban kikapcsolható (alapból be); `prefers-reduced-motion` mellett nem animál; a felület nem blokkol, kattintásra / pár másodperc után eltűnik; szöveg csak fordítási kulccsal, öt nyelven. Előtte kell: Figma-keret és a figurák (illusztráció / Lottie, licenc), a teljesítménykeret (lusta chunk). (a tulajdonos kérése, 2026-12-03) | — |

Addig minden workspace minden funkciót ingyen kap (`config('venttask.default_entitlements')`,
Null-billing); ha a számlázás jön, a meglévő adat a 10. szabály szerint legfeljebb csak olvashatóvá
válik, nem vész el.

## M6 — v1.1 (2026-11-29 óta aktív fázis)

Lásd `PHASE.md`. A tulajdonos 2026-11-29-i döntése: az alábbi régi M6-backlog **M7** néven marad, kivéve
a webes pusht (M6.7) és a Claude AI-asszisztenst (M6.9).

### M7 — a tulajdonos döntése (2026-12-01): ezek épülnek, a többi backlog marad

**Épül (M7, fázisterv jóváhagyásra a `PHASE.md`-ben):**
- **Nézetek:** Timeline, Táblázat, mentett nézetek;
- **Automatizáció és API:** automatizációk, API-tokenek, webhookok;
- **Együttműködés:** nyilvános board-link, közös leírás-szerkesztés (CRDT);
- **AI:** az asszisztensen túli AI (altask-bontás, összefoglaló — ADR-0016 keretében);
- **Egyéb:** task másolása workspace-ek között, KEK-rotáció (ADR-0017), Claude Teams-projekt összekötése;
- **Doksik:** doksi-sablon, kép és melléklet a doksiban, doksi a Jump back in / ⌘K listában.

**Kisebb backlog-tételek (H49–H62 átválogatás, 2026-12-01):** push-értesítésből szundi (1 óra / holnap);
⌘⇧↵ „Kész” gyorsbillentyű; projekt-duplikáláskor „ugyanazokat a tagokat hívd meg”; ventMail
`venttask_form_receipt` sablon + `VENTTASK_FORM_RECEIPT`; PDF-proofing; venture-design: világos chart-paletta,
`VtBadge warning` kontraszt; az `ai_busy` hibakód szövege az asszisztens-dialógusban.

**Backlog marad (2026-12-01):** számlázás (M5.1, M5.2), Trello- és monday-import, e-mailből task (H40),
mobil natív push, ventVault-driver, ventSupport / ventOS / ventPost integráció, v2 Vászon, v3 HR.

### A régi M6-backlog (eredeti lista)
Timeline · Táblázat · automatizációk · mentett nézetek · API-tokenek, webhookok · Trello- és
monday-import · e-mailből task (lásd lent) · push · nyilvános board-link · közös leírás-szerkesztés (CRDT) · AI ·
ventVault-driver · ventSupport / ventOS / ventPost integráció · task másolása workspace-ek között.

M6 által behúzva (nem M7 többé):
- **push:** csak a webes rész (Web Push, M6.7); a mobil natív push M7 marad;
- **AI:** csak a Claude AI-asszisztens (M6.9, ADR-0016); az egyéb AI (altask-bontás, összefoglaló)
  M7;
- ~~**e-mailből task** (M6.8 I2) szintén bekerült az M6-ba~~ → **visszakerült az M7-be** (lásd lent).

**E-mailből task — vissza az M7-be (a tulajdonos döntése, 2026-11-30: „most nem kell”).** A ventTask
oldala kész és megmarad (kontraktus `InboundMail`, Null / ventMail driver, webhook, cím-API, tesztek), de
a `venttask.features.mail_in` flag (env `VENTTASK_MAIL_IN`, alapból `false`) kikapcsolja: nincs
beállítás-kártya, a `/hooks/ventmail/inbound` és a személyes cím-API 404, cím nem keletkezik. Visszahozni
csak a ventMail-oldali blokkolók után (HUMAN-QUEUE H40, ventmail PR #72 draft — `docs/handoff/ventmail-inbound.md`):
- külön MX / IP az inboundnak, vagy Postal-továbbítás (a 25-ös port mindkét IP-n a Postalé);
- DNS: `mx.ventmail.app` A-rekord + PTR, `MX in.task.ventureco.app → mx.ventmail.app`, a domain
  DKIM / SPF / DMARC-ja;
- a ventMailnek **magának** kell ellenőriznie az SPF / DKIM / DMARC-ot (és `dkim_aligned`-et adnia) egy
  `Authentication-Results` fejléc elhitelezése helyett — **venture-security review**;
- payload-formátum döntés: A) a ventTask áll át a ventMail natív `forward(url)` formátumára (javasolt),
  vagy B) route-szintű `venttask-inbound/1` formátum a ventMailben;
- utána: route, `VENTMAIL_INBOUND_SECRET`, `VENTMAIL_INBOUND_LIVE`, és `VENTTASK_MAIL_IN=true`
  (emberi lépés); a jogi szövegek nyitott pontja (`resources/legal/README.md` 9.) lezárható.

Közös leírás-szerkesztés (CRDT): az M6.6 doksik csak If-Match + összevetés-nézet; a valós idejű
CRDT M7 (közös alap a v2 Vászonnal).

KEK-rotáció (M6 záró review, venture-security, 2026-11-30; ADR-0017): a `SecretSealer` envelope kapjon
kulcsazonosítót (`kid`), a régi KEK-kel csomagolt tokeneket egy job csomagolja újra, és a régi KEK csak
utána vehető ki — M7.

Claude Teams-projekt összekötése (a tulajdonos kérése, 2026-11-30): egy ventTask taskhoz vagy projekthez
hozzá lehessen kötni egy Claude (Teams) projektet — kétirányú hivatkozás (a taskon / projekten a Claude-
projekt linkje és állapota; a Claude-projektből a task / projekt), csak hivatkozás, tartalom nem szinkronizál
magától. Az ADR-0016 kerete érvényes (minden AI-hívás a `ClaudeAssistant` kontraktuson át, ember hagyja
jóvá). Előtte: tisztázni, milyen API-t / integrációs felületet ad erre a Claude Teams — M7.

Doksi-bővítések (a tulajdonos döntése, 2026-12-01, HUMAN-QUEUE H65 (1), (2), (7)) — M7: doksi-sablonok
(„From template” az üres doksin, Figma `157:26454`; a sablonok forrása előbb döntendő), kép és melléklet a
doksiban (eszköztár, `157:26298`; `files.doc_id`, kép-csomópont a Tiptap allowlistben, 9. szabály), és a
doksik a „Jump back in” / ⌘K legutóbbi listájában.

## M7 záró review utáni követők (2026-12-03, venture-security NIT-ek)

- `task.copied_out` audit outbox: a workspace-közi másolás forrás-auditja kerüljön outboxba (ma közvetlen írás).
- N1: fióktörlés közben már úton lévő webhook-küldés — a HTTP-ablak (a kérés már kiment, mire a payload nullázódik) zárása.

## M8 — Ügynökök, GitHub, események, chat és mobil (backlog, a tulajdonos döntése, 2026-12-06)

A teljes backlog-prompt: `docs/prompts/M8-backlog.md`. Nem indul magától; a tulajdonos nyitja meg a
`PHASE.md`-ben, vagy csomagot kér belőle. Forrás: a Tuff (AGPL) összevetése — csak ötlet, kódot nem
veszünk át.

| # | Csomag |
|---|---|
| M8.1 | monday.com-import — **megvalósítva, merge-re vár** (#119 → #120 → #121 → #122), terv: `docs/plans/M8.1-monday-terv.md` |
| M8.1b | AI-ügynökök mint tagok + MCP-szerver (nincs törlés) — a `docs/prompts/M8-backlog.md`-ben M8.1 |
| M8.2 | „Needs you”: kérdés választható opciókkal, Inbox-fül |
| M8.3 | Ügynök-beállítások: kitől fogad munkát, CLI / modell / párhuzamosság, lista ügynöknek, utasítás-doksi, statisztika |
| M8.4 | Helyi runner (`runner/`, npx) — taskonként friss Claude Code / Codex / Cursor az ügynök nevében, Stop |
| M8.5 | GitHub App: taskazonosító (`WEB-12`), PR / commit → státusz, `Fixes` → Kész, kétirányú issue-szinkron |
| M8.6 | Események a naptárban: résztvevők, ismétlés, időzóna, join-link, emlékeztető, ICS |
| M8.7 | Nyilvános doksi-link, doksi letöltése (MD / PDF / HTML; PDF a böngésző nyomtatásával), Mermaid és LaTeX |
| M8.8 | Melléklet-előnézet (CSV, XLSX, DOCX, MD), PDF- és táblázat-szöveg az ügynököknek |
| M8.9 | Listából taskok (ejtés, beillesztés, doksiból) |
| M8.10 | Offline olvasás (írás-sor nélkül), értesítés olvasatlanra |
| M8.11 | Chat: projektcsatornák, DM, thread, üzenetből task, task-kártya |
| M8.12 | Ütemezett üzenet, szoba némítása egy időre, „Emlékeztess” |
| M8.13 | Bejövő webhook csatornába (Slack-formátum) |
| M8.14 | „Seen by” posztokon, piszkozat-poszt |
| M8.15 | Projekteszközök be / ki és saját sorrend |
| M8.16 | Teljesítménybüdzsé CI-ben (10 000 task, 100 000 üzenet, < 200 ms) |
| M8.17 | Natív iOS-app (technológia-döntés előbb) |
| M8.18 | UX-polish I: billentyű a soron (x / s / p / a), több sor egyszerre, ablakcím, egységes eszközsáv, 404 ≠ nem elérhető, olvasás megvárja az írást, Inbox-kiemelés, fájlejtés a teljes felületre |
| M8.19 | UX-polish II: egyoszlopos task-képernyő, 1024 px töréspont, ikonsávra pattanó sidebar, magassághoz igazított lista + saját sorrend + rejtett szobák, azonnali keret, ⌘K legutóbbiak, képernyőn belüli keresés, személykártya, jelenlét, hangjelzés, egyszintű kommentthread, emoji-választó kereséssel, projektek oldal |
| M8.20 | Fázis-review, e2e, deploy |

## Függőségek biztonsági frissítése (2027-01-01, `composer audit`)

A `composer audit --no-dev` 13 éles csomagra jelez, köztük „high”: `symfony/http-foundation`, `symfony/mime`,
`symfony/http-kernel`, `phpseclib/phpseclib`, `guzzlehttp/guzzle`, `egulias/email-validator`. Külön csomag:
javító verziók (`composer update` csak ezekre), teljes kapu, review. Nem az M8.1 része. Lásd HUMAN-QUEUE H89.

## v2 — Vászon (Miro-szerű)

Csak gyűjtés, **nem épül**; a megkezdése tilos (M6 brief).

- végtelen vászon projektenként, „Whiteboard” fülként;
- cetlik, alakzatok, összekötők, szabadkézi rajz, szöveg;
- cetliből task egy mozdulattal, élő task-kártya a vásznon (állapot-szinkron);
- keretek és sablonok: retró, brainstorm, user story map, mind map, folyamatábra, SWOT;
- valós idejű közös szerkesztés, kurzorok (Yjs CRDT — közös alap az M7 közös leírás-szerkesztésével);
- szavazás, időzítő, prezentációs mód keretenként;
- komment a vászon egy pontjára, @említéssel;
- képek és fájlok (ventVault);
- export PNG / PDF, csak olvasható megosztási link;
- technológia-döntés előtt licencvizsgálat: az Excalidraw MIT; a tldraw SDK éles használathoz
  kereskedelmi licencet kér.

## v3 — HR modul (workspace-szinten bekapcsolható)

Csak gyűjtés, **nem épül** az M6 / M7 alatt. A tulajdonos döntése: 2026-11-29. Mielőtt sorra kerül:
spec, Figma (minden képernyő előre), fejlesztési terv, munkajogászi ellenőrző lista.

**Architektúra (döntés):**
- A ventTask modulja, nem külön app. Úgy épül, hogy később kiemelhető legyen:
  - saját modul: `app/Modules/Hr`, almodulokkal (törzs, jelenlét, szabadság, beosztás, export);
  - saját Postgres-séma (`hr`) RLS-sel;
  - a ventTask többi része csak publikus kontraktuson át lát belőle, pl. `AvailabilityQuery`:
    ki van távol mikor, ok nélkül.
- Workspace-szintű kapcsoló, csomaghoz köthető (ventPay entitlement). Kikapcsolva a HR-útvonalak
  404-et adnak, az adat megmarad.
- **Új szerep, HR admin.** Érzékeny adat (szerződés, bér, okmányok, távollét jogcíme, jelenléti ívek):
  - csak az owner és a HR admin látja, a sima admin sem;
  - a vezető a csapata jelenlétét és távolléteit „szabadságon / távol” szinten látja és hagyja jóvá;
  - a munkavállaló a sajátját látja;
  - az érzékeny mezők olvasása is auditált;
  - betegség okát nem tárolunk, csak jogcímet.
- Amíg nincs ventSign és ventVault:
  - `SignatureProvider` kontraktus: print & upload driver;
  - `HrDocumentStore` kontraktus: saját Wasabi, privát, ventSec-szkennelés, külön tárolási osztály,
    Object Lock (WORM), dokumentumtípusonkénti megőrzési idő (munkajogász adja meg);
  - később ventSign és ventVault driver, a modul kódja változatlan.

**Munkaidő-nyilvántartás (Mt. 134. §):**
- Rendes és rendkívüli munkaidő, készenlét (kezdet és vég), szabadság.
- Két mód, workspace-szinten választható:
  - napi tényleges rögzítés;
  - havi, beosztás alapú mód: az eltérés aznap kerül rá, hónap végén igazolás.
- **Jövőbeli napra tényleges munkaidő nem írható** (szerveroldali validáció). Beosztás, műszak és
  tervezett szabadság lehet jövőbeli.
- Múltbeli napok szerkeszthetők:
  - az eredeti érték megmarad;
  - rögzítjük, ki, mikor és miért módosította;
  - a jelenléti íven „módosítva” jelölés látszik.
- Havi lezárás: HR admin zárja, vagy az aláírt ív visszatöltésekor zárolódik. Ezután módosítás csak
  indokolt újranyitással lehet, és új ív-verzió készül.
- Figyelmeztetések (nem tiltás):
  - munkaidőkeret, beosztás-közlés határideje;
  - napi és heti pihenőidő, munkaközi szünet;
  - éves rendkívüli munkaidő-korlát, éjszakai munka, pótlék-jogcímek.
- Ünnepnapok és áthelyezett munkanapok évente frissíthető naptárként, országcsomaggal (HU, UK, UZ).
- Hatósági ellenőrzési export: munkaidő, beosztás és szabadság egy csomagban, egy időszakra.

**Jelenléti ív:** havi PDF munkavállalónként, aláírási helyekkel, verziószámmal és ellenőrző kóddal
(hash, QR). Kinyomtatják és aláírják, a szkennelt példány visszatölthető a hónaphoz.

**Szabadság-motor (magyar szabályok, konfigurációs táblában, nem kódba égetve):**
- alap- és pótszabadságok (életkor, gyermek, fiatal munkavállaló, fogyatékosság), apasági és szülői
  szabadság, betegszabadság;
- időarányosítás belépéskor és kilépéskor;
- munkavállaló kérésére kiadandó napok, előzetes közlés, átvitel;
- félnapos és órás távollét.

**Jóváhagyott funkciók:**
- **Önkiszolgálás:** egyenleg, kérelem, ív megtekintése és letöltése, saját dokumentumok, mobilról is.
- **Jóváhagyási láncok:** vezető → HR, helyettesítéssel; az approval-taskra és az Out of office-ra épül.
- **Csapatnaptár („ki van bent ma”):** a távollét automatikusan csökkenti a Workloadot.
- **Műszakbeosztás:** csere és nyílt műszakok.
- **Belépési módok:** web, mobil, kioszk/QR, opcionális geofence (DPIA-val). Biometria nincs.
- **Projektidő és jelenlét összekötése:** a T5 időmérése a munkaidőre épül, projektköltség-riport.
- **Távmunka és kiküldetés** nyilvántartása.
- **Munkavállalói törzs:**
  - adatlap, szervezeti ábra, szerződések, munkaköri leírás;
  - lejárat-figyelés: üzemorvosi alkalmassági, munkavédelmi oktatás, próbaidő, okmányok.
- **Be- és kiléptetés:** checklist a ventTask sablonjaiból (T6).
- **Bérszámfejtési export:** havi zárás után CSV/XLSX a NEXON, Kulcs-Bér és Novitax formátumában. A
  bérszámfejtés nem része a modulnak.

**Később, nem jóváhagyott:**
- bértranszparencia (EU 2023/970: munkakör-besorolás, bérsávok, bérkülönbség-riport);
- teljesítményértékelés, 1:1, célok, pulzus-kérdőív;
- eszközkezelés, költségtérítés.

**Referencia-szoftverek:**
- NEXON (hazai piacvezető, export-cél);
- Winbelépő (munkarendek, ledolgozások);
- Jibble (kioszk és mobilos rögzítés);
- Personio és HiBob (európai KKV-etalon);
- Factorial és Sesame HR (bizonyításra kész időrögzítés);
- Calamari (szabadságpolitika);
- Connecteam (műszak);
- BambooHR (törzs, önkiszolgálás).
