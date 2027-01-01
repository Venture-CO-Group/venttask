# ventMail — a ventTask tárolt sablonjai (M2.4)

A ventTask levelet **csak** a ventMailen át küld (`Mailer` kontrakt, `VentMailMailer`,
`POST /v1/messages`, `channel=transactional`, `Idempotency-Key`). A szöveget a ventTask a saját
ötnyelvű üzenetkatalógusából (`lang/*/app.json` → `mail.*`) a **címzett nyelvén** állítja elő; a
ventMail a három általános, márkázott sablonnal csak elrendez és küld. Így a ventMail-oldali sablon
nyelvfüggetlen, a fordítás egy helyen (a ventTask katalógusában) él, és a `check:i18n` őrzi.

Minden változó sima szöveg (escapelendő), HTML soha nem érkezik.

## `venttask_notification`

Egy értesítés (hozzárendelés, említés, hozzászólás-csokor, követett task változása, határidő).

| Változó | Tartalom |
|---|---|
| `subject` | a levél tárgya |
| `heading` | címsor (ugyanaz, mint a tárgy) |
| `context` | „A(z) {workspace} workspace-ben” |
| `excerpt` | hozzászólás-kivonat (≤160 karakter) vagy üres |
| `cta_label`, `cta_url` | „Megnyitás a ventTaskban” → a task |
| `settings_label`, `settings_url` | értesítési beállítások |
| `footer` | miért kapja a levelet |
| `locale` | a címzett nyelve (`en`, `hu`, `de`, `ru`, `es`) — `lang`/`dir` attribútumhoz |

## `venttask_digest`

Napi összefoglaló a címzett órájában és napjain, minden workspace-éből (ma esedékes + lejárt).

| Változó | Tartalom |
|---|---|
| `subject`, `heading`, `summary` | tárgy, címsor, „Ma esedékes: N, lejárt: M” |
| `tasks` | soronként egy task („{task} — {workspace}”), legfeljebb 20, `\n`-nel elválasztva |
| `more` | „és még N feladat” vagy üres |
| `cta_label`, `cta_url` | „A napom megnyitása” |
| `settings_label`, `settings_url`, `footer`, `locale` | mint fent |

### 2. verzió (M6.7 I4, HUMAN-QUEUE H41) — napi vagy heti összefoglaló

A kérés **visszafelé kompatibilis**: a fenti változók mind mennek (a `tasks` most minden szakaszt
sima sorokként visz, szakaszcímmel), az újak csak hozzáadódnak — a régi sablon változatlanul renderel.
A heti levél sablonneve a `VENTTASK_DIGEST_WEEKLY_TEMPLATE` (alapból `venttask_digest`; ha a ventMailben
elkészül a `venttask_digest_weekly`, erre állítható át).

| Új változó | Tartalom |
|---|---|
| `template_version` | `"2"` |
| `period` | `daily` vagy `weekly` |
| `summary` | (most) üdvözlés: „Jó reggelt, {név}! Ez vár rád ma / ezen a héten, N workspace-ből.” |
| `subject`, `heading` | napi: „A napod: N tétel” / „A napod a ventTaskban”; heti: „A heted · nov. 30 – dec. 6” |
| `overdue_heading`, `overdue_lines` | „Lejárt · N”, soronként „{task} · {dátum}” (üres szakasz: a cím `null`, a sorok üresek) |
| `due_heading`, `due_lines` | „Ma esedékes · N” / „Ezen a héten esedékes · N”; heti soron a nap neve |
| `assigned_heading`, `assigned_lines` | az időszakban nekem kiosztott, még nyitott taskok (ami már a fenti kettőben van, nem ismétlődik) |
| `mentions_heading`, `mentions_lines` | az időszak @-említései (task vagy projekt-üzenet; csak ami még látható) |
| `status_heading`, `status_lines` | a követett projektek státuszjelentései: „{projekt} — {állapot} ({szerző}, {dátum})” |
| `schedule` | lábléc-sor: „Hetente · hétfő 07:00 · módosítás: Beállítások → Értesítések” |

Minden szöveg a címzett nyelvén, a ventTask katalógusából (`lang/*/notify.json`); szakaszonként
legfeljebb 20 sor. Napi: a munkanapokon; heti: a hét első munkanapján; mindkettő a személy órájában,
helyi naponként egyszer (`digest_runs.frequency`), távollét alatt (ha kérte) és üres időszakban nincs levél.

## `venttask_invitation` (M3.1)

Meghívó egy workspace-be (spec 5.4). A nyelvet a meghívó választja; ha nem választ, a meghívó saját
felületi nyelve (M8.0; korábban angol).

| Változó | Tartalom |
|---|---|
| `subject`, `heading` | „{name} meghívott a(z) {workspace} workspace-be…”, „Csatlakozz: {workspace}” |
| `intro` | ki, hova, milyen szerepben — és (M8.0) melyik címmel kell belépni vagy a Venture-fiókot létrehozni. Ha `VENTMAIL_INVITATION_ADDRESS_IN_INTRO=false`, a cím helyett „azzal a címmel, amelyre ez a meghívó érkezett” |
| `recipient` | (M8.0) a meghívott címe, mindig megy — ez a megállapodott név (ventMail `docs/integration/manifests/venttask.json`). A sablon (ventMail 1.6.1-től) a saját, megbízható `recipient_email`-jét (a valódi To-cím) írja ki, a `recipient`-et elfogadja |
| `note` | a meghívó személyes üzenete (sima szöveg, ≤500) vagy üres |
| `cta_label`, `cta_url` | „Meghívó elfogadása” → `/invite/{token}` (48 karakteres token; csak a hash-e tárolt) |
| `expires` | „A meghívó 7 nap múlva lejár.” |
| `footer`, `locale` | mint fent |

Idempotencia-kulcs: `invitation:{invitation_id}:{token-hash eleje}` (az `invite:` előtagot a ventMail fenntartja) — az újraküldés új linket és új levelet jelent.

## `venttask_import_report` (M4.2)

Az import jelentése a futtatónak, ha a 4. lépésben kérte (spec 11, a futtató nyelvén).

| Változó | Tartalom |
|---|---|
| `subject`, `heading` | „Kész az Asana-import: N projekt, M task”, „Kész az import” |
| `summary` | mi érkezett meg, hány figyelmeztetés van |
| `cta_label`, `cta_url` | „A jelentés megnyitása” → `/w/{slug}/import/{run}` |
| `footer`, `locale` | miért kapja; a nyelv |

Idempotencia-kulcs: `import-report:{run_id}`.

## Kézbesítés

- `notifications:send` percenként: esedékes `notification_deliveries` → e-mail-beállítás, csendes
  órák a címzett időzónájában (utána megy), a hozzászólások taskonként és címzettenként 15 percen
  belül egy levélbe; küldés előtt újra ellenőrzi, hogy a címzett tag-e még és látja-e a taskot.
- `notifications:send --digests` óránként: napi vagy heti összefoglaló (M6.7); helyi naponként egyszer
  (`digest_runs`), és csak ha van mit mondani.
- Idempotencia-kulcs: `mail:{delivery_id}`, `digest:{sub}:{helyi dátum}`.

Élesítés: HUMAN-QUEUE H4 (a négy sablon felvétele a ventMailben, API-kulcs, `VENTMAIL_LIVE`).

## A kérés alakja (ventMail OpenAPI, `POST /v1/messages`)

- `Authorization: Bearer <VENTMAIL_API_KEY>` (scope `messages:send`, csatorna `transactional`), `Idempotency-Key`.
- Mezők: `from`, `to`, `subject` (a `subject` változóból), `template`, `o:tag=venttask`,
  `o:channel=transactional`, `v:locale`, és **`t:variables`**: az összes változó JSON-objektumként.
  A `t:variables` csak a rendereléshez kell, a ventMail eseményeiben nem jelenik meg — ezért kerül
  ide a tokenes link és a nevek is.
- Válasz: 202 elküldve; 409 `IDEMPOTENCY_KEY_REUSED` = ezzel a kulccsal már ment levél (kész).
  Végleges elutasítás (`MailRejected`) csak a kéréshez kötött okoknál: 422 `SUPPRESSED`,
  `NO_CONSENT`, `VALIDATION_RISK`, `INVALID_REQUEST`, és a 400-as formai hiba — ilyenkor az
  értesítés `failed`, az összefoglaló aznapra kimarad, a meghívó nem próbálkozik tovább. Minden más
  (a ventMail átmeneti kapu-okai: `DOMAIN_UNVERIFIED`, `QUOTA_EXCEEDED`, `RATE_LIMITED`,
  `SENDING_RESTRICTED`, `CHANNEL_DISABLED`, `GATE_ERROR`; 401/403 kulcscserénél; 409 „folyamatban”;
  429, 5xx) a következő futásban újra megy, ugyanazzal a kulccsal.

