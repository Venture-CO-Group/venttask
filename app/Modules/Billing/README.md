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

## Ülések (ventPay 1.33.0 — a HUMAN-QUEUE H6 5. lépés ventPay-oldali hiánya megszűnt)

- **Számlázható ülés** = `Tenancy\Queries\Seats::of()['used']` (spec 16): tulajdonos + adminok + tagok, plusz a
  csomag `guests.max` keretén **felüli** vendégek (a keretig a vendég ingyenes; függő meghívó nem számít), legalább 1.
  Egy definíció van: a felület is, a checkout is, a szinkron is ezt számolja.
- **Checkout:** per-ülés csomagnál (`venttask.ventpay.seats.plans`, alapból `team`, `business`) a kérés `quantity`-je a
  számlázható ülések száma, nem egy — a **célcsomag** vendégkeretével számolva (`venttask.ventpay.seats.guests`: Team 10,
  Business korlátlan, spec 16), mert a workspace még nem azon a csomagon van. A tükör `seats_quantity`-jét a checkout **nem**
  írja: egy meg nem erősített szám elnyelné a valódi változást; csak a ventPay visszakérdezése mondja meg.
- **Szinkron:** `MemberJoined` / `MemberLeft` / `MemberRoleChanged` (vendég-határt átlépő) / `MembershipChanged` (a ventSSO-tükör új
  tagja, törölt fiók távozása — ezekről nincs más esemény; a `MembershipChanged` nem `MemberJoined`, így az üdvözlő listenerek nem hallják) → `QueueSeatSync` →
  `SyncSeatQuantityJob`, `venttask.ventpay.seats.debounce_seconds` (60) késleltetéssel és `ShouldBeUniqueUntilProcessing`-gel:
  egy sor tagváltozás egy hívás, és a szám a futáskor számolódik, nem a sorba tételkor. Kérésben soha nem hív ki.
  Csak `VENTPAY_LIVE=true` mellett, csak ha van `subscription_id`; a job tovább szűr: futó állapot
  (`active`/`trialing`/`past_due`), per-ülés csomag, és hogy a szám tényleg változott-e (`seats_quantity` ≠ cél).
- **`PATCH /v1/subscriptions/{id}` `{quantity}`**, `Idempotency-Key` = `venttask-seats-` + sha256(`workspace|subscription|cél|szekvencia`).
  A szekvencia a `subscriptions_mirror.seats_changes`: a ventPay által *megerősített* változások száma. Ugyanannak a
  változásnak az újrapróbálása ugyanazt a kulcsot adja (a ventPay visszajátssza), a következő változás — akkor is, ha
  egy korábbi számra tér vissza (4 → 3 → 4) — újat; különben a ventPay a régi választ játszaná vissza.
- **Hibák** (`SeatSyncOutcome`): `422 quantity-not-applicable` / `quantity-above-price-tiers` (és minden más 4xx) →
  `Refused`: naplózva (`billing.seat_change_refused`), nem dob, nem újrapróbál — az újrapróbálás nem változtatna a
  válaszon, a döntés a tulajdonosé (HUMAN-QUEUE H6). `422 quantity-unchanged` → „már ott van”, a tükör utolér, változás
  nem számolódik. `409` (lezárt / szüneteltetett előfizetés, vagy a periódus még nem lépett tovább) → `Deferred`: egyetlen helyen kezelve — a tükör `seats_deferred_until`-t kap (`defer_seconds`, 900), addig sem az egyeztetés, sem a job nem kérdez, és a job **véget ér**, egyetlen késleltetett utódot hagyva (nincs `release`, így workspace-enként legfeljebb egy job él); egy visszakérdezés kerül sorba. A tartós tartalmi elutasítás (csak a 422 `quantity-not-applicable` / `quantity-above-price-tiers` / `not-proratable-by-day`; a 400 / 403 / 404 csak naplózott és auditált, soha nem megjegyzett) ujjlenyomata 24 óráig (`seats.refusal_hours`) — utána az egyeztetés még egyszer próbál —  (`seats_refusal`: subscription + plan-verzió + plan + cél, kód a `seats_refusal_code`-ban) megmarad: az egyeztetés és a job addig nem küldi újra, amíg ezek egyike nem változik; egyszer auditált (`billing.seats_refused`) és naplózott. Csönd / 5xx / 401 → a job újrapróbál,
  ugyanazzal a kulccsal.
- **Önjavítás — egyeztetés minden visszakérdezés végén** (`SyncSeatQuantity::reconcile`): ha az előfizetés fut, a csomag per-ülés,
  és a ventPay `quantity`-je ≠ a számlázható ülések (a **frissen visszaolvasott** csomag / `guests.max` szerint számolva), sorba kerül
  egy `SyncSeatQuantityJob`. Ez fedi: a kihagyott eseményt, az elveszett PATCH-választ, az `incomplete` alatti belépést, a Team→Business
  váltást és a Free→Team-et vendégekkel. A visszakérdezés, ha a ventPay száma eltér a tükörétől, a `seats_changes`-t is lépteti
  (elveszett 200 után se ütközzön a következő kulcs); a számlálót a sikeres PATCH atomikusan növeli.
- **Job:** `retryUntil` 48 óra (nincs `tries`: a 409-es `release` nem fogyasztja a próbákat), backoff 30/120/600 mp,
  `WithoutOverlapping(workspace)`. A válaszban hiányzó `quantity` nem a kért számot tárolja, hanem `null`-t (a visszakérdezés tölti).
- **A visszakérdezés az igazság:** `GET /v1/subscriptions/{id}` most `quantity`-t is ad, a `RefreshEntitlements` ezt írja a
  `seats_quantity`-be; amit a szinkron egy 200 után ír, csak átmeneti, és `checked_at = null`-lal visszakérdezést kér.
  Audit: `billing.seats_changed` (előtte / utána a darabszám).
- `Billing::changeSeatQuantity()` (a kontraktus) ugyanezt az utat használja a hívó saját kulcsával; 4xx / 409 → 422
  `billing_refused`, csönd → 503.
- **Hosztolt oldal:** a checkout és a kártyaoldal a ventPay `data.hosted_url`-jét (`/r/{token}`) adja tovább, és csak
  ennek hiányában (nincs, `null`, üres) az elavult `data.url`-t; https kötelező. Egy megadott, de nem https `hosted_url`
  nem cserélődik a szolgáltató címére (503 `billing_unreachable`). Az átirányítási cél pontos origin (https, userinfo nélkül)
  a `venttask.ventpay.hosted_origins` listán (`VENTPAY_HOSTED_ORIGINS`; alapból a ventPay saját címe + a két szolgáltatói origin,
  amíg az `url` a fallback — az `url` kivezetésekor a szolgáltatói origineket ki kell venni).
- **`app()` a `VentPayBilling`-ben szándékos:** a `SyncSeatQuantity` → `Seats` → `Billing` kör konstruktor-injektálva rekurzió
  lenne (`tests/Architecture/BillingDriverLocatorTest.php` őrzi).

## Nincs benne (M5.2)

Limitek kikényszerítése és a lefelé váltás (csak olvasható projektek kiválasztása), `read_only` hozzáférés, a `usage_counters` töltése, ülésenkénti
tárhely (`storage.gb` × ülés), a 14 napos próbaidő felülete, a csomagleírások
(`planBody`) a backendtől (most i18n-szöveg a felületen), Figma 117:7887.
