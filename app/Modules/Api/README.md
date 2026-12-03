# Api

Személyes API-kulcsok a `/api/v1`-hez (ADR-0020, M7.6) és a kimenő webhookok (ADR-0021, M7.7).

**Táblák:** `api_tokens`, `webhook_endpoints`, `webhook_deliveries` (bérlői, RLS)
**Fázis:** M7.6, M7.7

## Mit csinál

- **Kulcs:** `vtk_` + 32 véletlen bájt base62-ben + 6 jeles base62 CRC32 (`Domain/ApiTokenFormat`). Csak a
  SHA-256-ja és az első 8 jele tárolódik; a titok egyszer, a létrehozás válaszában látszik.
- **Hitelesítés:** `Http/Middleware/AuthenticateApiToken` a `web` csoport elején. `Authorization: Bearer …`
  esetén session, cookie és CSRF nélkül fut (a `StartSession`, `ShareErrorsFromSession` és
  `ValidateCsrfToken` helyén álló `…UnlessApiKey` változatok félreállnak), az `api_token` guardon a
  kulcs gazdájaként. Az ellenőrzések (`Application/Actions/AuthenticateBearer`): forma és
  ellenőrzőösszeg → élő kulcs a hash alapján → a gazda élő tagsága (vendég: visszavonás) → a slug a
  kulcs workspace-e (különben 404) → `read` csak GET / HEAD (403) → írás csak `api.enabled` mellett
  (402) → kulcsonkénti rate limit (429) → `last_used_at` percenként, az első használat auditálva.
- **Allowlist:** csak az `api.token`-nel jelölt útvonal fogad kulcsot (a modulok a saját
  `Routes/api.php`-jukban jelölnek); minden más 404.
- **Életciklus:** `MemberLeft` → a gazda kulcsai visszavonva (`revoked_by = system`); `WorkspaceDeleted`
  → a workspace minden kulcsa; `AccountErased` → a törölt fiók kulcsai törölve. `api-tokens:prune`:
  a 30 napnál régebben lejárt / visszavont sorok törlése.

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
a `tests/Architecture/ModuleBoundariesTest.php` védi. A route-jelölés az `api.token` alias (osztály-import nélkül).

## Rétegek

| Mappa | Mi van benne |
|---|---|
| `Domain` | a kulcs formátuma, hibák (401 / 402 / 403), az azonosított kulcs |
| `Application/Actions` | kiadás, visszavonás + Undo, Bearer-hitelesítés, automatikus visszavonás |
| `Application/Queries` | a Beállítások · API-kulcsok listája |
| `Http` | kontroller, request-validáció, a Bearer és a session nélküli middleware-ek |
| `Console` | `api-tokens:prune` |
| `Database/Migrations` | `api_tokens` + `venttask_api_token_for()` (SECURITY DEFINER) |
