# ADR-0027 — Több felelős egy taskon

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a funkciót a tulajdonos kérte (2026-12-02); a modell kötegelt jóváhagyásra (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.2a](../plans/M7-terv.md) · **Figma:** M7.2a `182:28544`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=182-28544>)

## Kontextus

Ma egy tasknak legfeljebb egy felelőse van: `tasks.assignee_sub`. Erre épül a `/v1` (`assignee_sub`
mező a PATCH-ben, a tömeges műveletben, a follow-upban), a láthatóság (projekt nélküli privát taskot a
létrehozója és a felelőse látja — `TaskAccess`; a hozzászóló a saját magához rendelt taskot
kipipálhatja), a valós idő (`TaskAudience`), az értesítések (kiosztás, határidő, emlékeztető), a Saját
napom, a Workload, a keresés-index, az export / import, a jóváhagyás (`DecideApproval`: a felelős dönt),
és a fióktörlés (`ForgetErasedAssignments`, H71 (1)). A tulajdonos 2026-12-02-én több felelőst kért egy
taskra. A `/v1` szerződést bővíteni szabad, változtatni nem; az élő rendszeren csak bővítő migráció
mehet.

## Döntés

- **Adatmodell:** új bérlői tábla `task_assignees (workspace_id, task_id, sub, position, created_at)`
  (`Schema::workspaceTable`, RLS-policy, FK a taskra cascade-del), PK (`task_id`, `sub`), unique
  (`task_id`, `position`). A `position` sűrű egész (0 = elsődleges); átrendezéskor a lista egészben
  íródik újra. Felelős-korlát: legfeljebb 20 / task (javaslat, H74 (2)).
- **Az elsődleges felelős marad a `tasks.assignee_sub`.** Invariáns: `assignee_sub` = a 0. pozíció
  `sub`-ja, és pontosan akkor `null`, ha a lista üres.
- **Egy írási út, dual-write:** a felelős-listát csak egy hely írja (`TaskWrites`-on belüli
  `TaskAssignees`), egy tranzakcióban a `task_assignees` sorokkal és az `assignee_sub`-bal; minden
  változás a task `version`-jét lépteti és outbox-eseményt ír. Architektúra-teszt tiltja az
  `assignee_sub` közvetlen írását ezen kívül; éjszakai konzisztencia-ellenőrzés jelez, ha az invariáns
  sérül. Backfill a meglévő `assignee_sub`-ból kötegekben; az olvasó utak a backfill után váltanak.
- **`/v1` — csak bővül:**
  - a task-Resource új `assignees: [sub, …]` tömböt kap sorrendben; az `assignee_sub` változatlan
    jelentésű (= elsődleges);
  - új végpont: `PUT /api/v1/w/{ws}/tasks/{id}/assignees {assignees: [sub, …]}` — a teljes lista,
    **If-Match kötelező** (7. szabály; új végpont, az ADR-0018 opcionális kivétele nem vonatkozik rá),
    ütközésnél 409 az aktuális állapottal;
  - a `PATCH … {assignee_sub}` a régi kliensnek változatlanul működik: **az elsődlegest cseréli**, a többi
    felelős marad (ha az új elsődleges már a listában volt, előre kerül); `null` az elsődlegest veszi
    ki, és a következő lép elő — a többi felelős nem vész el;
  - a tömeges `assign` és a follow-up `assignee_sub`-ja ugyanígy az elsődlegest állítja.
- **Szabályok minden felelősre:**
  - csak a workspace tagja lehet felelős; projektben lévő tasknál minden felelősnek látnia kell a
    projektet — **privát projektnél csak a projekt tagja** (2. szabály, a meglévő `checkAssignee`
    felelősönként);
  - projekt nélküli privát taskot minden felelőse lát (a `TaskAccess` „létrehozó vagy felelős” szabálya
    a listára bővül) — felelőst ilyen taskhoz csak az adhat, aki szerkesztheti;
  - a hozzászóló szerepű felelős kipipálhatja a taskot (spec 5.2), mint eddig az egyetlen felelős.
- **Következményes modulok:**
  - **Értesítés:** a kiosztás-értesítés minden **újonnan hozzáadott** felelősnek megy (aki már a listán
    volt, nem kap újat); határidő és emlékeztető minden felelősnek; a felelősök automatikusan követők;
  - **valós idő:** a `TaskAudience` minden felelősre, a listából kikerült is értesül (eltűnik nála);
  - **Saját napom, „Rám osztva” szűrő, keresés-index, mentett nézet szűrője:** bármelyik felelős egyezése
    elég;
  - **Workload:** a task **minden felelősénél teljes súllyal** számít (a becslés nem oszlik el —
    javaslat, H74 (2));
  - **export:** a meglévő „Assignee” oszlop marad (elsődleges), új „Assignees” oszlop a teljes listával;
    **import:** az Asana egy felelőst ad, az elsődleges lesz;
  - **workspace-közi másolás** (ADR-0026): felelősönként szűrve; **automatizáció** (ADR-0022): az
    `assign` a listához ad; **webhook** (ADR-0021): a payload a `/v1` Resource, így az `assignees[]` is.
- **Tag eltávolítása, fióktörlés:** a nyitott taskok listájáról a sor törlődik, a többiek pozíciója
  tömörödik, szükség esetén új elsődleges lép elő (verzió +1, audit `task.unassigned`, outbox). Az
  eltávolító „átadás” választása a kilépő helyére a kijelölt tagot teszi (ha már a listán volt, csak
  kivesz). A teljesített taskok ugyanazt a szabályt követik, mint ma az `assignee_sub` (H71 (1)): a
  felelős megmarad, „Törölt felhasználó” néven.
- **Felület:** a felelős-választó többes kijelöléssel, avatar-stack a kártyán, a listán és a panelen;
  optimista felület visszaugrással és hibatoasttal (6. szabály); öt nyelv; mobil.

## Következmények

- Séma: expand-only; az `assignee_sub` nem szűnik meg és nem változik a jelentése.
- Tesztek: TenantIsolation (`task_assignees`), RoleMatrix, ProjectVisibilityWalker (privát projekt: nem
  tag felelős 422), régi `/v1` kliens viselkedése (PATCH `assignee_sub` → elsődleges csere, a lista
  marad), If-Match / 409 a listán, értesítés csak az új felelősnek, fióktörlés előléptetéssel.
- A nézetek, az API, az automatizáció és a webhook (M7.3–M7.8) már a listára épül, ezért ez a csomag
  előttük készül.

## Elvetett alternatívák

- **`assignee_subs text[]` oszlop a `tasks`-on:** sem FK, sem sorrend-egyediség, sem hatékony
  „Rám osztva” index; a fióktörlés és a tag-eltávolítás tömbműveletekkel bonyolultabb.
- **Az `assignee_sub` megszüntetése:** a `/v1` szerződés változása lenne (tilos).
- **`PATCH {assignee_sub: null}` = minden felelős törlése:** a régi kliens csendben adatot törölne a több
  felelősű taskon.
- **Felelős helyett „közreműködő” külön szerep:** két fogalom ugyanarra; a kérés a felelős többesítése.

## A tulajdonos döntései (2026-12-02)

- Jóváhagyás-típusú tasknál **bármelyik felelős** dönthet (jóváhagy / változtatást kér / elutasít); az első döntés számít, a többiek látják.
- Legfeljebb 20 felelős egy taskon; a Terhelésben a task minden felelősnél teljes értékkel számít.

## A megvalósítás utáni döntések (a tulajdonos, 2026-12-02, M7.2a review)

- **Kijelölhetők listája:** a `GET …/projects/{p}/assignable` a projekt szerkesztőjének (és felette) visszaadja,
  kik adhatók felelősnek — privát projektnél a projekt tagjait. Elfogadva: egy privát projekt szerkesztői maguk is
  a projekt tagjai; hozzászóló / olvasó 403, aki nem látja a projektet, 404.
- **Eldöntött jóváhagyás:** más felelős nem írhatja felül (422 `approval_already_decided`), csak aki döntött; az
  M6.10 előtti, döntéshozó nélküli jóváhagyás több felelősnél „más döntésének” számít.
- **Irányítópult, „becsült vs. naplózott” személyenként:** a becslés minden felelősnél teljes értékkel számít, a
  naplózott idő pedig annál, aki naplózta (az időbejegyzés szerzője) — nem az elsődleges felelősnél. Aki csak
  naplózott, felelős nélkül is külön sor.
- **CSV-export:** az „Assignees” oszlop a meglévő fix oszlopok végére kerül, az egyedi mezők elé.
- **Éjszakai eltérés-javítás:** a régi kód írását „az elsődleges cseréje” szerint pótolja; `null` esetén a
  következő felelős lép elő.
- **„Mind törlése”** a választóban Visszavonás-toast nélkül marad (a Figma nem írja elő); hiba esetén Újra.

## Korábbi nyitott kérdések (lezárva)

- **Jóváhagyás-típusú task több felelőssel** (HUMAN-QUEUE H74 (1)): ma a felelős dönt (`DecideApproval`).
  Javaslat: csak az **elsődleges** dönthet (a mai szemantika változatlan); alternatíva: bármelyik
  felelős, vagy mindenkinek jóvá kell hagynia.
- **Felelős-korlát és Workload-súly** (H74 (2)): 20 felelős / task, a task minden felelősnél teljes
  súllyal számít.
