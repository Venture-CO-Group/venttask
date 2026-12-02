# ADR-0024 — CRDT: Yjs a Reverb fölött, REST-append + jelzés + pull

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — az új függőségeket (`yjs`, `y-protocols`, `@tiptap/extension-collaboration` +
caret) a tulajdonos 2026-12-01-én jóváhagyta; a modell kötegelt jóváhagyásra (M7.0). **Módosítja az
ADR-0012-t.**
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.10, M7.11](../plans/M7-terv.md) · **Figma:** M7.10–11 `167:26638`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26638>)

## Kontextus

Az ADR-0012 szerint a v1-ben nincs CRDT: mezőszintű utolsó-író-nyer If-Match-csel, a leírás
zárolás-jelzéses („X épp szerkeszti”). A csatornán **tartalom soha nem utazik**: vékony üzenet megy, a
kliens az API-n át olvas újra, így minden láthatósági szabály ott érvényesül. Az M7 valós idejű közös
leírás-szerkesztést kér a task-panelen. A Yjs a Tiptap natív CRDT-je, de szerveroldalon a Yjs-állapotot
nem tudjuk értelmezni: nincs megbízható, karbantartott PHP-implementáció, és a Node-sidecar (Hocuspocus,
y-websocket) a zárt stacken kívül esik. Így a szerver nem validálhatja a bináris update-eket, a
kanonikus, validált állapotnak máshonnan kell jönnie.

## Döntés

- **Könyvtár:** Yjs + `@tiptap/extension-collaboration` (+ caret), a Tiptap 3.33-hoz pinelve; saját
  chunkban, lustán töltve.
- **Szállítás: REST-append + vékony Reverb-jelzés + pull.**
  - `POST /api/v1/w/{ws}/crdt/{subject}/{id}/updates` — az update bytea (≤ 64 KB), a
    `client_update_id` adja az idempotenciát (unique). A szerver subjectenként monoton `seq`-et oszt
    (sorzárral), és a meglévő jogosultsági úton ellenőriz: aki a leírást ma szerkesztheti
    (`crdt.write`, TaskAccess, 2. szabály).
  - Commit után vékony üzenet `{type:'crdt', subject, id, seq}` az új privát csatornán
    `crdt.{ws}.{subject}.{id}` (új `CrdtChannel` authorizer: tagság a szervertől, utána a subject
    láthatósága).
  - A kliensek `GET …/updates?after=seq`-kel húznak. **Az ADR-0012 „tartalom soha a csatornán” elve
    marad.**
- **Awareness** (kurzor, kijelölés) Reverb whisperrel, csak relatív pozícióval; nem tartós. A megjelenített
  név és szín a Reverb-hitelesítés jelenlét-adatából jön, **nem az üzenetből** (hamisítás ellen). A
  kliens-eventek rate limitje marad.
- **Perzisztencia:** `crdt_updates` (`subject_type` = `task_description` | `doc`, `subject_id`, `seq`,
  `update`, `client_update_id`, `author_sub`, `epoch`, `created_at`) és `crdt_snapshots` (`state` ≤ 1 MB,
  `upto_seq`, `epoch`), mind bérlői tábla RLS-sel. 500 update felett egy kliens snapshotot tölt fel; a
  snapshot előtti update-ek 7 nap után törlődnek.
- **Kanonikus állapot = validált Tiptap JSON checkpoint.** A kliens debounce-olva (5 s tétlenség, blur,
  legkésőbb 30 s) a Tiptap JSON-t és a `crdt_seq` + `epoch` párt küldi; a szerver a `RichText`
  allowlisttel validál (nem allowlistes csomópont 422, a kanonikus nem változik), és If-Match-csel írja a
  `tasks.description` / `description_text` mezőt. Régebbi `seq`-et vagy más `epoch`-ot nem fogad el. A
  keresés, az @-említés értesítése és a `/v1` **mindig a kanonikus JSON-ból** dolgozik, soha a Yjs-
  állapotból.
- **Epoch-reset nem CRDT-s írásnál:** ha a leírás más úton változik (`/v1 PATCH`, az asszisztens,
  automatizáció, import), `epoch++`, `crdt.reset` jelzés megy, és a kliensek a kanonikus JSON-ból
  újraindulnak; a régi epoch update-jei elutasítottak. Adatvesztés legfeljebb az utolsó checkpoint óta
  gépelt, még nem checkpointolt szöveg — a felület ezt reset-toasttal jelzi.
- **DoS- és méretvédelem:** update ≤ 64 KB, snapshot ≤ 1 MB, rate limit tagonként; betölthetetlen vagy
  hibás állapotnál a kliens a kanonikus JSON-ra esik vissza (és új epoch-ot kér). A megjelenítés a
  ProseMirror-séma szerint szűr, így a CRDT-be csempészett, allowlisten kívüli csomópont sem renderelődik.
- **Jogvesztés:** a csatornáról kitett tag `revoked` üzenetet kap (ADR-0012 M3.1), a további
  update-je 404 / 403.
- **Hatókör:** az infra a `doc` subjectet is ismeri, de az M7-ben csak a task-leírás kapcsol CRDT-módba;
  a projekt-doksi marad If-Match + összevetés-nézet (backlog).

## Az ADR-0012 módosítása

- „CRDT nincs a v1-ben” → a task-leírás CRDT-vel szerkeszthető (ez az ADR); minden más mező marad
  utolsó-író-nyer If-Match-csel.
- „a leírás zárolás-jelzéses” → a leírás „X és Y szerkeszti” presence-sort kap, zárolás nélkül.
- A vékony üzenet és az újraolvasás elve változatlan.

## Következmények

- A szerver nem bízik a Yjs-állapotban: a kanonikus JSON az egyetlen, amit validálunk és amire építünk.
- A venture-security-nek ez kevés lehet; akkor a Node-sidecar stack-bővítést igényel (tulajdonosi döntés).
- Tesztek: két böngészőkontextus konvergenciája ≤ 1 s, jogvesztés → `revoked`, nem allowlistes
  checkpoint 422, `/v1 PATCH` → reset, más workspace csatornája tiltott, TenantIsolation az új táblákon.

## Elvetett alternatívák

- **Node-sidecar (Hocuspocus / y-websocket):** a szerveroldali validálást megoldaná, de a zárt stacken
  kívül esik (új futtatókörnyezet, üzemeltetés).
- **Tartalom a Reverb-csatornán (whisper-update):** megsértené az ADR-0012 elvét, és sem jogosultság-
  ellenőrzés, sem tartósság nem lenne az írás útján.
- **Operational Transformation saját szerverrel:** saját algoritmus és szerverállapot; a Tiptap-ökoszisztéma
  a Yjs-re épít.
- **A zárolás megtartása:** nem teljesíti a közös szerkesztés célját.

## Megvalósítás (M7.10, 2026-12-02)

- **Plusz tábla: `crdt_subjects`** (bérlői, RLS) — subjectenként egy sor: ennek a sorzárja osztja a
  monoton `seq`-et, itt van az aktuális `epoch`, és a kanonikus JSON ujjlenyomata
  (`md5(description::text)`), amire az epoch épül. Más ujjlenyomat = más úton változott → új epoch.
- **Útvonalak:** `/api/v1/w/{slug}/crdt/task_description/{task}` (`GET` állapot, `GET/POST /updates`,
  `POST /snapshots`, `POST /checkpoint`, `POST /reset`). A `doc` subject a jogosultságban és a
  csatornán ismert, HTTP-útvonala nincs. Minden a `venttask.features.crdt` mögött (alapból ki).
- **Seed:** üres epochot csak az első szerkesztő tölt fel a kanonikus JSON-ból (`if_empty`, különben
  409 `crdt_not_empty`, a vesztes a nyertesét tölti be) — nincs közös kliens-id.
- **Betölthetetlen állapot:** a szerkesztő kliense `POST /reset`-tel új epochot kér (rate limit,
  csak a saját epochjára); az olvasó a kanonikus szöveget mutatja hibajelzéssel.
- **DoS-korlátok:** update ≤ 64 KB, ≤ 4 MB/perc/tag; snapshot ≤ 1 MB, csak ha a szerver kérte
  (`snapshot_due`), mindig csak a legutolsó marad; a legutóbbi snapshot óta 16 MB fölött új epoch;
  egy pull ≤ 2 MB.
- **Megőrzés (`crdt:prune`, naponta):** a halott epoch sorai azonnal, a snapshot előtti update-ek
  7 nap után; a más úton változott szövegű (pl. törölt fiók említése átcímkézve) és a 30 napnál
  régebbi, tétlen epoch újraindul a kanonikusból — így a régi napló nem őriz törölt szöveget.
- **Jogvesztés:** a szerveroldali `revoked` üzenet (ADR-0012 M3.1 TODO) még nincs — a kliens a
  következő kérés 404/403-ánál zárja a csatornát és a presence-t. A szerveroldali küldés az M7.11
  dokumentált követő feladata (tulajdonosi döntés, 2026-12-02).

## Tulajdonosi döntések (2026-12-02)

1. **`@tiptap/y-tiptap` 3.3.1** (a collaboration kötelező peerje) jóváhagyva, pinelve.
2. **`crdt_subjects` tábla**, 3. **`POST …/reset` és `if_empty`**, 6. **törlés utáni takarítás a
   napi `crdt:prune`-ban**, 7. **a CRDT-update nem része a személyes adat exportjának** (rövid életű
   bináris napló), 8. **awareness a csatorna presence-változatán** (`presence-crdt.*`, a küldőt a
   Reverb hitelesíti): így marad, ahogy megépült.
4. **Külön leírás-verzió:** `tasks.description_version` (bővítő, alapértéke 1, backfill nélkül).
   - A CRDT-checkpoint **csak** a `description_version`-t lépteti, a `tasks.version`-t nem — gépelés
     közben a panel más mezőinek If-Match PATCH-e nem kap 409-et. Ugyanaz a szöveg újra semmit nem léptet.
   - Minden más leírás-írás mindkettőt lépteti, és új epochot indít (mint eddig): a `PATCH` kifejezetten,
     minden más út (import, törlés utáni átcímkézés, bejövő levél…) egy `tasks` triggeren át
     (`tasks_description_version`: ha a leírás változott és az író nem léptette, +1).
   - A task-erőforrás új mezője `description_version` (csak bővítés).
   - **`PATCH /tasks/{id}` `description`-nel: opcionális `If-Match-Description`** fejléc a leírás
     verziójával (külön fejléc, nem az If-Match újraértelmezése — a két verzió független marad), az
     ADR-0018 mintájára, mert a `/v1`-et bővíteni szabad, szűkíteni nem (a koordinátor döntése,
     2026-12-02, az M7.6 külső hívói miatt): ha jön és elavult, 409 `version_conflict` a `current`
     állapottal; ha hibás alakú, 428 `if_match_description_required`; ha nem jön, az írás a régi módon
     megy át (csak az If-Match a `version`-nel), mindkét verziót lépteti és új epochot indít — a
     közben checkpointolt szöveget ilyenkor felülírja, ahogy a régi kliens eddig is. OpenAPI 0.4.0.
   - A ventTask kliense a leírás mentésekor küldi; az offline sor 409-feloldása a saját,
     érintetlen leírás-változást az aktuális `description_version`-re teszi.
5. A szerveroldali `revoked` küldés az M7.11 követő feladata.

## Újra-review után (2026-12-02)

- Új epochnál a régi epoch naplója azonnal törlődik (nem éjjel); a jelzés csak commit után megy.
- A seed (`if_empty`, a teljes kanonikus szöveg egy update-ben) a snapshot-korlátig (1 MB) mehet;
  minden más update 64 KB.
- A checkpoint 422-je (allowlist, méret) nem indít resetet: a szöveg marad és szinkronizál, a
  felület jelzi, hogy leírásként nem mentődött. Írásnál a 403 olvasó módot jelent, nem kizárást.
- Elfogadott maradék kockázat: a snapshot ellenőrizetlen bináris állapot, amit csak a később
  csatlakozó tölt be; a kanonikus szöveg ettől függetlenül csak az allowlisten át változik.

## M7.11 — a task-panel bekötése és a szerveroldali jogvesztés-jelzés (2026-12-02)

- **`crdt.revoked` / `crdt.access`** (az M7.10 követő feladata, ADR-0012 M3.1): ha valaki elveszítheti a
  hozzáférést — tag eltávolítása (`MemberLeft`), szerepváltás (új Tenancy-esemény: `MemberRoleChanged`, a
  tagság-tükörből), projekt láthatóságának vagy tagjainak változása, a task kikerül egy projektből, lekerül
  róla valaki, vagy törlődik —, a szerver a kérésen kívül (`RevokeLostCrdtAccess`, `realtime` sor) újra
  ellenőrzi a közösen szerkesztett subjecteket (`crdt_subjects` sor van rá, legfeljebb 500 a legutóbb
  aktívak közül): ismert személynél (`MemberLeft`, szerepváltás, levett felelős) a `CrdtSubjects`
  szabályával; aki elvesztette **és jelen van** a subject presence-csatornáján (Reverb HTTP API,
  `PresenceDirectory`), `crdt.revoked`-ot kap a `sub`-jával — a kliense bezárja a munkamenetet, a
  többiek (akik eddig is látták a sorban) kiveszik a presence-sorból. Ahol nincs jelen, nem megy semmi;
  ahol a jelenlét nem ismert, `crdt.access` (`sub` nélkül) — így egy `sub` soha nem jut olyanhoz, aki
  addig nem látta. Szerepváltásnál csak lefokozás indít ellenőrzést. Ha nem tudni, ki láthatta előtte
  (a projekt láthatósága változott vagy tagot vettek ki belőle — a `ProjectChanged` új, bővítő `fields`
  mezője mondja meg —, a task kikerült egy projektből vagy törlődött), `crdt.access` megy a task
  egész részfájának (altaskok is) subjectjeire: minden kliens húz, akinek 404 jön, bezár. A job a
  commit után kerül sorba (`afterCommit`), egyedi (10 s) és egyszer fut. Csak azonosító és szám
  utazik, szöveg soha.
- Ismert maradék: a jelzés egy jól viselkedő klienst zár; egy rosszindulatú kliens a csatornán maradhat,
  de tartalmat nem kap (a tartalom csak az API-n át jön, ami minden kérésnél ellenőriz), a társai pedig
  kiveszik a presence-ből. Reverb-kapcsolat bontása (`terminate_connections`) nincs.
- **Felület:** a task-panel leírása a flag mögött a CRDT-szerkesztő (Figma `167:26638`): presence-sor,
  kurzor tokenszínnel (csak a témát követő tokenek — accent, success, warning, info —, hogy a címke
  világos témában is olvasható legyen) és névcímkével (telefonon csak szín), kijelölés 28 %-os árnyalattal, reduced motion
  mellett címke-animáció nélkül; Szinkronban / Mentés / Offline / Újrakapcsolódás; hibatoast Újra gombbal;
  reset-toast; olvasó mód lakat-jelzéssel; jogvesztés-kártya. Kikapcsolt flagnél a klasszikus szerkesztő.
- **Csomag:** a `crdt` kézi chunk csak a Yjs-t (`yjs`, `y-protocols`, `lib0`) kapja; a Tiptap-kötés és a
  kiterjesztések a lusta `CrdtDescription` chunkban vannak — különben a Rollup a ProseMirrort is a `crdt`
  chunkba húzná, és a klasszikus szerkesztő is letöltené a Yjs-t.
- **Élesítés:** a flag élesben ki marad; a bekapcsolás és a kill switch a `docs/runbooks/deploy.md`-ben,
  a tulajdonosi lépés a HUMAN-QUEUE H81-ban.
