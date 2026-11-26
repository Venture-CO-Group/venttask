# HUMAN-QUEUE

Emberi döntést vagy hozzáférést igénylő tételek. A runner ide ír, amikor Null-driverbe vagy
hitelesítő adathoz ütközik — és nem kerüli meg.

| # | Tétel | Blokkol | Állapot |
|---|---|---|---|
| H1 | 2–3 valódi Asana-export (CSV **és** JSON) → `docs/fixtures/asana/` (személyes adat kitakarva) | M0.1, M4 | nyitott |
| H2 | ventSSO: `venttask` OIDC kliens (dev + prod redirect URI), szervezeti API állapota (létrehozás, meghívó, `membership.changed`, `locale` claim) | M0.3, M3.1 | nyitott — az M0.3 Fake-kel kész; amíg nincs OIDC kliens, a helyi böngészős belépés nem megy végig (a tesztek Socialite-mockkal futnak). A `VentSsoIdentityDirectory` végpontjai feltételezettek, élesítés előtt egyeztetendők. Eltérés a spec 5.1-től: a szerepet most az org API-ból tükrözzük (belépéskor + 5 percenként), nem a `resource_access.venttask.roles` claimből; a `membership.changed` webhook M3.1 Ugyanez zárja az M0.4 Playwright pszeudo-lokalizációs bejárását (`tests/e2e/pseudo-locale.spec.ts`, most `test.fixme`) és az M0.5 shell /mockup-verify-át (1440×900, 390×844; en/de/ru — `tests/e2e/shell.spec.ts`, most `test.fixme`; komponens-szinten lefedve). |
| H3 | Wasabi bucket `venttask-dev` / `venttask-prod`, CORS, kulcspár | M2.2 | nyitott |
| H4 | ventMail: ventTask-sablonok öt nyelven, API-kulcs, `VENTMAIL_LIVE` | M2.4 | nyitott |
| H5 | DE / RU / ES szövegek anyanyelvi lektorálása | M5 előtt | nyitott |
| H6 | ventPay: termék, árak (HUF/EUR/USD), webhook-titok, `VENTPAY_LIVE` | M5.1 | nyitott |
| H7 | ventSec scan API végpont és kulcs, `VENTSEC_SCAN_LIVE` | M2.2 után | nyitott |
| H8 | Szerződő entitás, ÁSZF + DPA | M5 előtt | nyitott |
| H9 | Asana PAT az éles átálláshoz | M5.8 | nyitott |
| H10 | Space Grotesk webfont cirill jelkészletének ellenőrzése | M0.5 | nyitott |
| H11 | `socialite-ventsso` és `@venture/*` csomagok elérése (GitHub-jogosultság a Mac minin) | bootstrap | kész helyben (2026-11-25): a socialite-ventsso publikus; a `@venture-co-group/design` + `ui` a GitHub Packagesből `gh auth token`-nel települ |
| H12 | CI-olvasás a privát npm-csomagokra: GitHub → Packages → `design` és `ui` → *Package settings* → *Manage Actions access* → **Add repository: `venttask`, Read**. Enélkül a CI `npm ci` lépése 403 | M0.2 CI zöld, GHCR image | kész (2026-11-25, Tamás) |
| H13 | Éles topológia: mi ül a Caddy előtt (LB / tunnel)? Ha van, a Caddyben `trusted_proxies` + `php_fastcgi { env REMOTE_ADDR {client_ip} }`, és élőben ellenőrizni, hogy a throttle a valódi kliensre kulcsol | éles deploy | nyitott |
| H14 | Döntés megerősítése: ventSSO-kiesésnél az utolsó tagság-tükör legfeljebb 60 percig szolgál (utána 503, `venttask.tenancy.membership_max_staleness_seconds`); szinkron 5 percenként. Rendelkezésre állás vs. visszavonás késése | M0.3 (beállítva, módosítható) | megerősítésre vár |
| H15 | Audit-megőrzés (spec 18: 24 hónap): az `audit_logs` append-only (trigger minden szerepnek tilt), ezért a lejárt sorok törlése / archiválása (ventSec-továbbítás?) owner-szintű, dokumentált eljárás kell; döntés: archív hely és módszer | M5.6 előtt | nyitott |
| H16 | Workspace-váltó gyorsbillentyűje: a spec `⌘⇧W`-t ír (uiux §4, §9), de ezt Chrome / Firefox / Safari lefoglalja (ablak bezárása), az oldal nem kapja meg. Az M0.5 bekötötte (működik, ahol eljut), de a jelzést levette a triggerről. Döntés kell egy másik kombinációról (pl. `⌘K`-ból „Switch workspace”, vagy `mod+shift+o`), ADR-0008/spec 13.4 frissítéssel | M1.4 előtt | ✅ döntés (2026-11-26): `G` majd `W` sorozat (egybetűs, szövegmezőben nem él); spec 13.4 / uiux §4 frissítve |
| H17 | M0.5 eltérés a uiux §4-től: a tablet ikonsáv (64 px) hoverre nem nyílik ki (a címkék rejtve, képernyőolvasónak megvannak). A /mockup-verify (H2) után döntendő, kell-e | M1.2 előtt | ✅ döntés (2026-11-26): nem kell |
| H18 | M1.1 láthatósági döntések jóváhagyása: (1) a privát (projekt nélküli) task felelőse látja és kipipálhatja (commenter) — a spec 4 szerint a privát listát „más nem látja”; (2) ADR-0003 „Policy osztályok” helyett `ProjectAccess` / `TaskAccess` (Application\Queries) + alapértelmezett láthatósági global scope a Project és Task modellen, route-bejáró teszttel (`tests/Architecture/ProjectVisibilityWalkerTest.php`). Ha rendben, az ADR-0003 és a spec 4 frissítendő | M1.4 előtt | ✅ jóváhagyva (2026-11-26): a felelős látja és kipipálhatja; ADR-0003 elfogadva, spec 4 frissítve |

## Szabály

- `*_LIVE` flaget csak ember billent át, ebben a fájlban dátummal rögzítve.
- Ha egy feladat itt lévő tétel miatt nem fejezhető be: a Null-driverrel kész, a teszt zöld, a
  hiányt ide írod, és a PR leírásában hivatkozol rá.
