# ADR-0020 — Személyes API-kulcs a /v1-hez

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — az irányt a tulajdonos 2026-12-01-én jóváhagyta (a terv „API-hozzáférés” döntése);
a részletek kötegelt jóváhagyásra (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.6](../plans/M7-terv.md) · **Figma:** M7.6 `167:26622`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26622>)

## Kontextus

A spec 17. fejezete a v1.1-re ígéri a „nyilvános API személyes tokennel” felületet a `/api/v1`-en. Ma a
`/api/v1` csak ventSSO-sessionnel (Inertia + JSON, CSRF-fel) érhető el. A Venture-platform szabálya
szerint az identitás, a login és a token-kibocsátás gazdája a ventSSO. A ventSSO-nak ma nincs olyan
útja (agent / token exchange, `aud` = ventTask), amellyel egy külső szkript vagy integráció
workspace-hez kötött, korlátozott jogú hozzáférést kaphatna; ez cross-repo munka lenne. Precedens a
családban: a ventMail saját API-kulcsa. A tulajdonos 2026-12-01-i döntése: **ventTask-kiadott
személyes API-kulcs**, a ventSSO-tokenes út backlog.

## Döntés

- **A kulcs nem identitás, hanem a gazda ventSSO-tagságának korlátozott delegálása.** Egy kulcs egy
  ventSSO-felhasználóé (`owner_sub`) és **egy workspace-é**; jelszót, logint, MFA-t nem helyettesít, és
  semmit nem tud, amit a gazdája abban a workspace-ben élőben ne tudna.
- **Formátum:** `vtk_` + 32 véletlen bájt base62-ben + 6 jeles base62 CRC32-ellenőrzőösszeg. A prefix és
  az ellenőrzőösszeg titokszkennelést tesz lehetővé (hamis találat nélkül), és elgépelést a hálózati
  hívás előtt kiszűr. Megjelenítéshez a `prefix` (8 jel) tárolódik.
- **Tárolás:** `api_tokens` bérlői tábla (`Schema::workspaceTable`, RLS) — `token_hash` = SHA-256 (char 64,
  unique). Lassú hash (Argon2 / bcrypt) nem kell: 256 bit véletlen mellett a nyers erő nem reális, a
  keresés pedig hash-egyezéssel megy. A kulcs **egyszer látható**, a létrehozás válaszában; titkosított
  másolat nincs (nem kell újramutatni), logba, Inertia propba, auditba nem kerül.
- **Scope:** `read` (csak GET / HEAD) és `write`. Lejárat: alapból 90 nap, legfeljebb 365; lejárat nélküli
  kulcs nincs.
- **Hitelesítés:** új `AuthenticateApiToken` middleware a `/api/v1/w/{slug}/…` alatt. Ha
  `Authorization: Bearer vtk_…` érkezik, a kérés **session, cookie és CSRF nélkül** fut (a session meg sem
  nyílik; ha mellette cookie is jön, azt figyelmen kívül hagyja). A token workspace-e ≠ slug → 404 (nem
  árulja el, hogy a kulcs létezik). Visszavont, lejárt, hibás ellenőrzőösszegű vagy ismeretlen kulcs →
  401, egységes `{message, errors, code}` formában.
- **Élő jogok:** a gazda tagságát és szerepét minden kérésnél a szerver számolja (`ScopeToWorkspace`
  tagság-tükre, 1. szabály); a kulcs jogosultsága sosem több a gazdáénál; a privát projekt és task a gazda
  láthatósága szerint (2. szabály). A kilépett vagy eltávolított tag kulcsa azonnal halott.
- **Route-allowlist:** csak az `api.token`-nel jelölt útvonalak érhetők el kulccsal; minden más 404. Nem
  érhető el: `me/*`, az asszisztens, az integrációk, a token-kezelés maga, az exportletöltés, a
  workspace-törlés. Egy kulccsal nem lehet új kulcsot kiadni. Az `Idempotency-Key` és az If-Match
  szabálya (7. szabály) kulccsal is ugyanaz.
- **Rate limit:** 600 kérés / perc / kulcs (429).
- **Életciklus:** audit `api_token.created`, `.revoked`, `.first_used`; a `last_used_at` legfeljebb
  percenként frissül. Tag eltávolításakor, kilépéskor, fióktörléskor és workspace-törléskor minden
  érintett kulcs visszavonódik (`revoked_by` = rendszer). A visszavonás a felületen rövid
  Visszavonás-toasttal megy, utána végleges (4. szabály).
- **Ki kezeli:** a tag a sajátját; az owner / admin mindenkiét látja és visszavonja (de más nevében nem
  ad ki kulcsot); vendég: 404 (vendég nem kaphat kulcsot).
- **Entitlement:** `api.enabled`, fails-open (Null-billing), a számlázásig nyitott (tulajdonosi döntés
  2026-12-01). Túllépéskor (10. szabály) semmi nem törlődik: a meglévő kulcsok csak olvasni tudnak (írás
  402), új kulcs nem adható ki.
- **OpenAPI:** `securitySchemes.bearerAuth`, a kulccsal elérhető útvonalak jelölve.

## Következmények

- Új `app/Modules/Api` modul (tokenek; később webhookok, ADR-0021); a többi modul a jelölést a saját
  `Routes/api.php`-jában kapja.
- A contract-guard „egy képesség — egy gazda” kérdésére a válasz: identitást és logint továbbra is csak a
  ventSSO ad; a kulcs a ventSSO-tagságra épülő, workspace-be zárt, visszavonható delegálás. Ha a ventSSO
  agent / token exchange útja megszületik, a ventTask azt **mellé** veszi fel (backlog), a `vtk_` kulcs
  addig is működik.
- Tesztek: TenantIsolation (`api_tokens`), RoleMatrix (`api_token.manage_other`), ProjectVisibilityWalker
  és GuestWalker kulccsal is, kulcs-szivárgás teszt (log, Inertia, hibaválasz).
- Backlog: a `vtk_` prefix bejelentése titokszkennelő partnerprogramokba (emberi lépés).

## Elvetett alternatívák

- **ventSSO-tokenes hozzáférés most:** a helyes hosszú távú irány, de cross-repo munka és csúszás; a
  tulajdonos backlogba tette.
- **Laravel Sanctum personal access token:** saját `users` táblát feltételez (nincs, CLAUDE.md), és nem köt
  workspace-hez.
- **Workspace-szintű (gazda nélküli) szolgáltatás-kulcs:** nem lenne kinek a jogaival futnia, és a
  láthatósági szabály (2. szabály) nem lenne értelmezhető; ha kell, később külön ADR.
- **Titkosított, újramutatható kulcs:** felesleges kockázat; elveszett kulcs helyett újat kell kiadni.
