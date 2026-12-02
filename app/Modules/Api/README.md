# Api

A nyilvános integrációs felület: kimenő webhookok (ADR-0021, M7.7); személyes API-kulcsok (ADR-0020, M7.6).

**Táblák:** `webhook_endpoints`, `webhook_deliveries` (bérlői, RLS)
**Fázis:** M7.7

## Kimenő webhookok (ADR-0021)

- **Ki kezeli:** a workspace owner / admin (`ManageWebhookEndpoints`); mindenki másnak minden útvonal 404.
- **Endpoint:** `https`, 443 / 8443, IP-literál és helyi név nélkül (`Domain/EgressPolicy`). Mentéskor és
  minden kézbesítés előtt: DNS-feloldás, **minden** cím nyilvános, a kapcsolat az ellenőrzött IP-re
  pinnelve, átirányítás nincs, 5 s, 64 KB olvasás (`Infrastructure/SafeHttpClient`,
  `CurlWebhookTransport`). Élő küldés csak `WEBHOOKS_LIVE=true` mellett (a szerver egressének
  megnyitása emberi lépés); addig a Null-driver semmit nem küld, a kézbesítések várnak.
- **Titok:** `vtwh_…` (32 véletlen bájt), KEK-sealed (`secret_sealed`, `SealedColumns`), csak a prefix
  olvasható; rotációkor 24 órán át a régi is aláír (`t=…,v1=<új>,v1=<régi>`).
- **Események:** `task.created|updated|completed|deleted`, `comment.created`, `project.created|updated`,
  `member.joined` (`Domain/WebhookEvents`). Outbox → `EventSubscriptions` (Platform; egyszer eseményenként,
  az import okozta soha — 8. szabály) → `EnqueueWebhooks`: a payload a `/v1` alak az endpoint
  létrehozójának élő jogaival (2. szabály), endpointonként és eseményenként egy sor.
- **Kézbesítés:** saját Horizon-sor (`webhooks`), legfeljebb 8 kísérlet ~22 órán belül, 2xx = siker;
  3 napnyi hiba → automatikus kikapcsolás + Inbox-sor a létrehozónak. A létrehozó admin-jogának vagy
  tagságának elvesztése, illetve a fiók törlése → kikapcsolás + Inbox a többi adminnak.
- **Megőrzés:** payload 7 nap, naplósor 30 nap, törölt endpoint 1 nap (Visszavonás) — `webhooks:prune`.

## Határok

Más modul ezt a modult csak a `Domain\Contracts`, a `Domain\Events` és az `Application\Queries`
névtéren át érheti el. `Infrastructure`, `Http`, `Application\Actions` és `Database` belső —
a `tests/Architecture/ModuleBoundariesTest.php` védi.

## Rétegek

| Mappa | Mi van benne |
|---|---|
| `Domain` | egress-szabály, aláírás, titok-formátum, eseménykatalógus, `WebhookEndpointDisabled` |
| `Application/Actions` | kezelés, sorba vétel, kézbesítés, kikapcsolás, Visszavonás |
| `Application/Queries` | endpoint-lista, kézbesítési napló |
| `Application/Jobs` | `SendWebhookDelivery` (`webhooks` sor) |
| `Http` | kontroller, request-validáció |
| `Infrastructure` | `SafeHttpClient`, curl- és Null-transport, DNS-feloldó |
| `Console` | `webhooks:dispatch` (percenként), `webhooks:prune` (naponta) |
| `Database/Migrations` | `webhook_endpoints`, `webhook_deliveries` |
