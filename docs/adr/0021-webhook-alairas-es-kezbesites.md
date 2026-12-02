# ADR-0021 — Kimenő webhookok: aláírás és kézbesítés

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a tulajdonos kötegelt jóváhagyására (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.7](../plans/M7-terv.md) · **Figma:** M7.7 `167:26626`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26626>)

## Kontextus

A spec 17. fejezete kimenő webhookokat ígér (`task.created`, `task.updated`, `task.completed`,
`task.deleted`, `comment.created`, `project.created`, `member.joined`) HMAC-SHA256 aláírással és
exponenciális újrapróbával. A ventTask ma a ventSSO és a ventMail webhookjait **fogadja**, a családi
sémával: `t=<unix>,v1=<hex HMAC-SHA256("<t>.<nyers body>")>`, 5 perces tűréssel, `hash_equals`-szal
(`VentSsoWebhookSignature`). A kimenő hívás új kockázatot hoz: a szerver a felhasználó által megadott
URL-re küld kérést (SSRF, DNS-rebinding — a belső Meilisearch vagy a Reverb `/apps` elérhetővé válna),
és a payload workspace-adatot visz ki.

## Döntés

- **Aláírás (a családi séma):** `X-VentTask-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>`;
  mellette `X-VentTask-Event` (eseménytípus) és `X-VentTask-Delivery` (kézbesítés-azonosító, ULID). Minden
  kísérlet friss `t`-t és aláírást kap; a body bájtra azonos. Az OpenAPI webhooks szakasza ellenőrző
  példát ad (`hash_equals`, 5 perces tűrés, a nyers body-n).
- **Titok:** endpointonként 32 véletlen bájt (`vtwh_` prefixszel megjelenítve), a létrehozáskor és
  rotációkor egyszer mutatjuk. A HMAC-hoz a nyílt titok kell, ezért nem hash, hanem **KEK-sealed**
  (`webhook_endpoints.secret_sealed`, `SecretSealer` v2 — ADR-0019; aad
  `venttask:webhook:{workspace}:{endpoint}`): külső rendszert véd, ADR-0017 „kétes esetben KEK”. A
  `secret_prefix` a felismeréshez marad.
- **Rotáció 24 órás átfedéssel:** az új titok mellett a régi `previous_secret_sealed` +
  `previous_until` (most + 24 h) alatt él; addig a fejléc mindkét aláírást viszi:
  `t=…,v1=<új>,v1=<régi>`. Lejárat után a régi titok törlődik.
- **Kézbesítés: legalább egyszer.** Az outbox-fogyasztó (közös `EventSubscriptions` réteg a Platformban;
  az M7.8 is ezt használja) eseményenként és endpointonként egy `webhook_deliveries` sort ír, unique
  (`endpoint_id`, `event_id`): ugyanaz az esemény egy endpointra egyszer kerül sorba, és sikeresen
  egyszer megy ki. A fogadó a `X-VentTask-Delivery` alapján deduplikál; sorrend nem garantált, a
  payload `created_at`-ja és a resource `version`-je dönt.
- **Payload:** `{id, type, created_at, workspace{id, slug}, data{…/v1 Resource}}` — ugyanaz a Resource,
  mint a `/v1`-en (csak bővülhet). A payload a sorba vételkor készül **az endpoint létrehozójának élő
  jogaival**: amit ő nem lát (privát projekt, privát task), az nem megy ki; ha a jogát közben elvesztette,
  az esemény kimarad. Az újrapróba ugyanazt a body-t küldi. A `task.deleted` csak azonosítót visz. A
  payload 7 napig marad az újraküldéshez, utána purge.
- **Import:** az import okozta események nem mennek ki webhookon (8. szabály: az import értesítést nem
  küld); a `cause = import` jelölés az outbox-eseményen dönti el.
- **Újrapróba és kikapcsolás:** 2xx = siker; minden más (3xx is — átirányítást nem követünk), timeout vagy
  hálózati hiba = hiba. Legfeljebb 8 újrapróba exponenciális, jitteres ütemezéssel kb. 24 órán belül. Ha
  az endpoint 3 napja folyamatosan hibázik (`failing_since`), automatikusan kikapcsol (`disabled_at`),
  és a létrehozó Inbox-sort kap; az újrabekapcsolás emberi lépés. Saját Horizon-sor: `webhooks`.
- **SSRF-szabály** (saját `SafeHttpClient`, mentéskor **és** minden kézbesítéskor):
  - csak `https`, csak a 443-as vagy 8443-as port, userinfo nélkül; IP-literál URL tilos (422);
  - DNS-feloldás után **minden** A / AAAA címnek nyilvánosnak kell lennie: tiltott a loopback, a privát
    (RFC 1918), a link-local (benne `169.254.169.254`), a CGNAT (`100.64/10`), a `0/8`, a multicast és a
    fenntartott tartomány, IPv6-ban `::1`, `fc00::/7`, `fe80::/10`, és az IPv4-be leképzett címek a belső
    címük szerint;
  - **IP-pinnelés:** a kapcsolat az ellenőrzött IP-re épül (a TLS-ellenőrzés és az SNI a hosztnévre), így
    a két feloldás közti DNS-rebinding hatástalan; átirányítás nincs;
  - 5 s timeout, a válaszból legfeljebb 64 KB olvasás; a válasz body-ja nem tárolódik, csak a státuszkód,
    az időtartam és a hibakód.
- **Ki kezeli:** a workspace owner / admin (`webhook.manage` a RoleMatrixban); tag és vendég 404. A
  webhook workspace-adatot visz egy külső rendszerbe, ez admin-döntés. Ha a létrehozó elveszti az admin
  szerepét vagy a tagságát, az endpoint kikapcsol, és a többi admin Inbox-sort kap.
- **Felület:** endpoint-lista, szerkesztő, „Teszt-ping”, kézbesítési napló, kézi újraküldés.
- **Entitlement:** a webhook a Business-csomaghoz kötött (spec 16), fails-open a számlázásig (tulajdonosi
  döntés 2026-12-01). Túllépéskor (10. szabály) semmi nem törlődik: új endpoint nem vehető fel, a
  meglévők szerkeszthetetlenek.

## Következmények

- Új táblák az `Api` modulban: `webhook_endpoints`, `webhook_deliveries` (bérlői, RLS); workspace-törléskor
  minden törlődik.
- A `SealedColumns` regiszter (ADR-0019) bővül a `webhook_endpoints.secret_sealed`-del.
- HUMAN-QUEUE: a szerver kimenő HTTPS-egressének engedélyezése (venture-infra); a webhook-feltételek az
  ÁSZF-ben.
- Tesztek: aláírás-ellenőrzés a dokumentált példával, rotációs átfedés, delivery-id egyediség, SSRF-mátrix
  (`http://`, `localhost`, `10.x`, `169.254.169.254`, IPv6, rebinding), láthatósági szűrés a létrehozó
  jogaival, TenantIsolation.

## Elvetett alternatívák

- **Pontosan egyszeri kézbesítés:** hálózaton nem garantálható; a delivery-id-s legalább-egyszeri
  modell a piaci gyakorlat.
- **Vékony esemény (csak azonosító) és visszaolvasás az API-n:** a fogadótól API-kulcsot követelne; a
  `/v1` Resource a payloadban egyszerűbb, a jogszűrés így is a létrehozóé.
- **APP_KEY-es titok:** a titok külső rendszert hitelesít; az ADR-0017 szerint ilyenkor KEK.
- **Aszimmetrikus (Ed25519) aláírás:** a család fogadói HMAC-ot ellenőriznek; eltérő séma csak zavart okozna.
- **Tetszőleges port és http:** a belső szolgáltatások elérésének kockázata miatt nem.
