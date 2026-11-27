# ventMail — a ventTask tárolt sablonjai (M2.4)

A ventTask levelet **csak** a ventMailen át küld (`Mailer` kontrakt, `VentMailMailer`,
`POST /v1/messages`, `channel=transactional`, `Idempotency-Key`). A szöveget a ventTask a saját
ötnyelvű üzenetkatalógusából (`lang/*/app.json` → `mail.*`) a **címzett nyelvén** állítja elő; a
ventMail a két általános, márkázott sablonnal csak elrendez és küld. Így a ventMail-oldali sablon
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

## Kézbesítés

- `notifications:send` percenként: esedékes `notification_deliveries` → e-mail-beállítás, csendes
  órák a címzett időzónájában (utána megy), a hozzászólások taskonként és címzettenként 15 percen
  belül egy levélbe; küldés előtt újra ellenőrzi, hogy a címzett tag-e még és látja-e a taskot.
- `notifications:send --digests` óránként: napi összefoglaló; helyi naponként egyszer
  (`digest_runs`), és csak ha van mit mondani.
- Idempotencia-kulcs: `mail:{delivery_id}`, `digest:{sub}:{helyi dátum}`.
- A meghívó-levél (`venttask_invitation`) a tagkezeléssel együtt készül (M3.1).

Élesítés: HUMAN-QUEUE H4 (a két sablon felvétele a ventMailben, API-kulcs, `VENTMAIL_LIVE`).
