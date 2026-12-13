# Billing

Entitlement-tükör a ventPay-ből, a Billing kontraktus (ventPay / Null), előfizetés indítása és
kártyacsere a ventPay hosztolt oldalain. Saját fizetési logika, ár és kártyaadat nincs.

**Táblák:** `subscriptions_mirror`, `entitlements`, `usage_counters` (bérlői táblák, RLS)
**Fázis:** M5.1 (kész: driver, tükör, webhook, checkout / kártyaoldal); M5.2: limitek, lefelé váltás

## Határok

Más modul ezt a modult csak a `Domain\Contracts`, a `Domain\Events` és az `Application\Queries`
névtéren át érheti el. `Infrastructure`, `Http`, `Application\Actions` és `Database` belső —
a `tests/Architecture/ModuleBoundariesTest.php` védi.

## Driver

`venttask.drivers.billing`: `VENTPAY_LIVE=false` → `NullBilling` (minden workspace a
`venttask.default_entitlements`-et kapja, semmi nem megy ki); `VENTPAY_LIVE=true` → `VentPayBilling`.
A kapcsolót csak ember billenti (HUMAN-QUEUE H6).

## A ventPay-kapcsolat (ventPay `docs/openapi/ventpay-v1.yaml`, `docs/webhook-consumers.md`)

- **Hitelesítés:** ventSSO `client_credentials` token (`VentPayTokenProvider`), `resource` = a ventPay
  címe (az `aud`), scope `ventpay:entitlements.read subscriptions.read subscriptions.write
  checkout.write`. Titkosítva cache-elve, 401-re elfelejtve, soha nem logolva. Hitelesítő adat nélkül
  semmi nem megy ki (fail-closed); https kötelező (`local` / `testing` kivételével); átirányítást nem követ.
- **Ügyfél-hivatkozás:** `venttask:ws_<workspace ULID>` (`CustomerRef`). Csak pontosan ez a minta a miénk;
  más előtag, `[forgotten]`, `null`, hiányzó kulcs → figyelmen kívül.

## Entitlementek (spec 16, ADR-0013)

- `entitlementsFor()` **soha nem hív ki a kérésben**: a tükörből olvas. Ha a pillanatkép 5 percnél
  régebben volt ellenőrizve (vagy nincs), sorba tesz egy visszakérdezést (`RefreshEntitlementsJob`,
  workspace-enként egyedi). Az aláírt webhook azonnal sorba teszi.
- A visszakérdezés (`RefreshEntitlements`): `GET /v1/entitlements` a tárolt `ETag`-gel
  (`If-None-Match`). `200` → új pillanatkép + features; `304` → a pillanatkép megújul; `404` → csomaggal bíró
  pillanatképet **soha nem ír felül** (lehet konfigurációs hiba; a 72 óra attól még lejár), csomag nélküli
  workspace-nél viszont a ventPay válasza „nem ügyfél” → megválaszoltként, csomag nélkül rögzül (Free);
  ventPay-hiba → a régi marad, a job újrapróbál (`ShouldBeUniqueUntilProcessing`: a futás közben érkező
  esemény új visszakérdezést tesz sorba).
  Tervváltáskor (`plan` / `access`) audit: `billing.plan_changed`.
- **72 órás türelmi idő:** a pillanatkép a ventPay utolsó válaszától (`synced_at`) 72 óráig érvényes.
- **Free-profil** (`venttask.free_entitlements`, a spec 16 Free oszlopa, a tulajdonos megerősítésére vár):
  ha a ventPay már válaszolt, de semmit nem ad — nincs `plan`, `access = revoked`, „nem ügyfél” (404), vagy
  a pillanatkép 72 óránál régebbi. A `venttask.default_entitlements` (minden nyitva) csak addig él, amíg a
  ventPay egyszer sem válaszolt (és a Null-driverrel). Elvenni itt sem veszünk el semmit: a kereten
  felüli adatok kezelése (csak olvasható projektek) az M5.2.
- **Leképezés** (`EntitlementMapping`): a ventPay `features` `null` = korlátlan, `0` = nincs a csomagban.
  Logikai kulcs: be, ha a korlát `null` vagy > 0. Számkulcs: a korlát, korlátlan = `1 000 000`. A ventPay
  által nem küldött kulcs az alapértéket kapja → **a ventPay katalógusban minden csomagnak minden kulcsot
  fel kell sorolnia**: `seats.max`, `projects.active.max`, `guests.max`, `storage.gb`, `file.max_mb`,
  `views.calendar`, `views.timeline`, `custom_fields.enabled`, `private_projects.enabled`,
  `public_board_links.enabled`, `trash.retention_days`, `api.enabled`, `webhooks.enabled`.

## Webhook — `POST /webhooks/ventpay`

- Titok nélkül (`VENTPAY_WEBHOOK_SECRET`) 404. A **v2 aláírás** kötelező (`X-VentPay-Signature-V2`:
  `t=…,v2=…`, üzenet `"{t}\n{event id}\n{event type}\n{nyers törzs}"`, a hex kulcs szövegként, ±300 s
  mindkét irányban, legfeljebb 4 `v2`, konstans idejű összehasonlítás) → különben 401.
- Deduplikáció az `X-VentPay-Event-Id`-n (`processed_events`, a UUID-ből képzett 26 jeles kulcs).
- Csak `entitlement.changed`, `subscription.changed`, `subscription.canceled` a saját `customer_ref`-fel
  vált ki visszakérdezést; a payloadból semmi nem kerül tárolásra. Egy `subscription_id` csak tipp:
  `GET /v1/subscriptions/{id}`, és csak akkor marad meg, ha a ventPay szerint a mi workspace-ünké.
- Gyors 204; a munka sorban fut.

## Beállítások · Számlázás (`/w/{slug}/settings/billing`, csak tulajdonos)

- `GET /api/v1/w/{slug}/billing` — a tükör, ár nélkül.
- `POST …/billing/checkout` `{ plan: team|business, currency: HUF|EUR|USD }` — `POST /v1/checkout-sessions`
  a configban megadott plan-verzióval (`VENTPAY_PLAN_TEAM`, `VENTPAY_PLAN_BUSINESS`; üres = nem
  választható), `interval` = `VENTPAY_INTERVAL` (alapból `year`, spec 16). A válasz a hosztolt oldal címe.
- `POST …/billing/portal` — `POST /v1/billing-portal-sessions` (kártyacsere).
- Mindkettő `Idempotency-Key`-t követel; a ventPay-nek workspace-hez és művelethez kötött saját kulcs megy.
  `idempotent:secret`: a válasz (a hosztolt oldal bearer-linkje) nem kerül az `idempotency_keys`-be; ugyanaz
  a kulcs újra → 409 `idempotency_not_replayable`, a kliens új kulccsal kér.

## Ülések — `changeSeatQuantity()`

`POST /v1/subscriptions/{id}/change` a futó előfizetés jelenlegi plan-verziójával, `quantity` és
`reason: quantity_change`, a hívó `Idempotency-Key`-ével. Futó előfizetés nélkül nem hív ki.
**Ismert ventPay-hiány:** a ventPay ma a csak darabszám-változást ugyanazon a plan-verzión elutasítja
(ventPay BACKLOG „Férőhely-váltás (quantity-only change) külön packet”), és a checkout sem fogad
`quantity`-t — ezért a hívás ma 422 `billing_refused`-dal zárul, és **nincs automatikusan bekötve** a
tagság-változásokra. A bekötés a ventPay-bővítés után (lásd HUMAN-QUEUE H6).

## Nincs benne (M5.2)

Limitek kikényszerítése és a lefelé váltás (csak olvasható projektek kiválasztása), `read_only` hozzáférés, a `usage_counters` töltése, ülésenkénti
tárhely (`storage.gb` × ülés), automatikus ülés-szinkron, a 14 napos próbaidő felülete, a csomagleírások
(`planBody`) a backendtől (most i18n-szöveg a felületen), Figma 117:7887.
