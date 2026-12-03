# ADR-0022 — Automatizáció-modell és hurokvédelem

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a lánc max. mélységét (3) a tulajdonos 2026-12-01-én jóváhagyta; a többi
kötegelt jóváhagyásra (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.8](../plans/M7-terv.md) · **Figma:** M7.8 `167:26630`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26630>)

## Kontextus

Az M7.8 projekt-szintű szabályokat vezet be („ha a task a Kész szekcióba kerül → legyen kész”). A
szabály emberi kattintás nélkül ír, valaki **más nevében**, és a saját írása újabb eseményt kelt: két
egymást kioltó szabály, vagy egy tömeges művelet × sok szabály végtelen láncot vagy eseményvihart
okozhat az outboxon. Az írásnak ugyanazon a jogosultsági, RLS-, If-Match- és audit-úton kell mennie,
mint az emberi írásnak (Action az egyetlen hely, CLAUDE.md).

## Döntés

- **Modell:** `automation_rules` bérlői tábla (projekthez kötött). Egy szabály verziózott JSON-hármas
  (`schema_version`):
  - `trigger`: `task.created | task.moved_to_section | task.completed | field.changed | due.approaching |
    comment.added` (a `comment.added` a tulajdonos döntése, 2026-12-02, M7.8 / H80);
  - `conditions`: legfeljebb 5, `{field, op, value}`, ÉS-kapcsolattal;
  - `actions`: legfeljebb 5, sorrendben — `assign | move_to_section | set_field | add_label |
    set_due_relative | complete | add_comment | notify | create_subtask` (a `create_subtask` a
    tulajdonos döntése, 2026-12-02, M7.8 / H80). Az `assign` a felelős-listához ad (ADR-0027);
    ha a task felelős nélküli, az új felelős lesz az elsődleges.
  A szerver mentéskor sémára validál (ismeretlen trigger / akció / mező 422); a hivatkozott szekció,
  mező, címke és személy a projekté kell legyen. Szabad szöveg csak az `add_comment`-ben és a
  `create_subtask` címében, sima szövegként
  (Tiptap JSON allowlist, nyers HTML soha).
- **Futás:** az outbox-feliratkozó réteg (`EventSubscriptions`, ADR-0021-gyel közös) eseményenként a
  projekt engedélyezett szabályaira jobot indít (saját Horizon-sor: `automations`). Idempotens a
  (szabály, esemény) páron: `automation_runs` unique (`rule_id`, `event_id`) — ugyanarra az eseményre
  egy futás van.
- **Kinek a nevében:** a szabály a **létrehozója** nevében fut, a jogát **futáskor** újraellenőrzi
  (tagság, projekt-szerep, a task láthatósága). Ha elvesztette, a szabály `paused` lesz
  (`paused_reason`), és a létrehozó Inbox-sort kap; tagság elvesztésekor a projekt adminjai.
- **Írás:** kizárólag a meglévő Actionökön át (`UpdateTask`, `PlaceTask`, `TaskWrites`, Fields, komment),
  a task **friss verziójával** (If-Match, 7. szabály). 409-nél egy újrapróba friss olvasás után, utána
  a futás `conflict`. Az aktivitás-sor „„X” automatizáció” jelöléssel, az audit szereplője a létrehozó,
  `cause` = a szabály.
- **Hurokvédelem:**
  - az automatizáció okozta esemény `cause = automation:{rule_id}` és `depth` mezőt hordoz (az
    outbox-esemény metaadata, additív);
  - a szabály **saját hatására** nem fut újra (az eseménylánc bármely korábbi `cause`-ában szereplő
    szabály kimarad);
  - **`depth` ≤ 3** (tulajdonosi döntés): a 3. mélység fölötti esemény már nem indít szabályt;
  - szabályonként 100 futás / perc felett automatikus szünet (`paused_reason = rate`) és Inbox-sor a
    létrehozónak; a tömeges művelet taskonként egy eseményt ad, de a korlátban **egy eseménynek**
    számít (az eseményei közös `cause_batch` azonosítót hordoznak; a futás `batch_id`-ja szerint
    számolunk; tulajdonosi döntés, 2026-12-02).
- **Import alatt nem fut** (8. szabály szelleme): a `cause = import` eseményre szabály nem indul.
- **Értesítés:** az automatizáció okozta változás ugyanúgy értesít, mint az emberi (pl. kiosztás); a
  `notify` akció a projekt látóinak szólhat csak.
- **Ki kezeli:** a projekt-admin (és a workspace owner / admin) — `automation.manage`; a többieknek a
  futásnapló olvasható, ha látják a projektet. A törlés Visszavonással megy (4. szabály).
- **Megőrzés:** `automation_runs` 30 nap; tartalmat nem tárol, csak azonosítót, státuszt, hibakódot,
  `depth`-et.

## Következmények

- Új táblák: `automation_rules`, `automation_runs` (bérlői, RLS); `ForgetErased*` a `created_by`-ra (a
  törölt fiók szabályai `paused` lesznek, nem törlődnek).
- A Notifications modul új eseménycsoportot kap („automatizáció szünetel”).
- Tesztek: depth-teszt két egymást kioltó szabállyal, önhatás-teszt, rate-szünet, jogvesztés → szünet +
  Inbox, import nem indít, egy esemény = egy futás, RoleMatrix.
- Backlog: „Webhook küldése” akció, időzített (cron) trigger, workspace-szintű (projekteken átívelő)
  szabály.

## Elvetett alternatívák

- **Rendszer-szereplő („bot”) nevében futás:** megkerülné a 2. szabályt (privát projekt), és nem lenne
  kinek a jogát elveszíteni.
- **Szinkron futás az írás tranzakciójában:** egy hibás szabály az emberi írást is elbuktatná, és a
  láncok a kérésidőt növelnék.
- **Csak a `depth` korlát, önhatás-szűrés nélkül:** két szabály a 3 mélységig így is pörögne minden
  eseményen.
- **Szabad kifejezésnyelv (szkript):** validálhatatlan, és túlmegy a specen.
