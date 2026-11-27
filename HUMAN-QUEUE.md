# HUMAN-QUEUE

Emberi döntést vagy hozzáférést igénylő tételek. A runner ide ír, amikor Null-driverbe vagy
hitelesítő adathoz ütközik — és nem kerüli meg.

| # | Tétel | Blokkol | Állapot |
|---|---|---|---|
| H1 | 2–3 valódi Asana-export (CSV **és** JSON) → `docs/fixtures/asana/` (személyes adat kitakarva) | M0.1, M4 | nyitott |
| H2 | ventSSO: `venttask` OIDC kliens + szervezeti API | M0.3, M3.1 | **részben — 2026-11-26 megvizsgálva.** (a) **OIDC kliens — KÉSZ (2026-11-26):** a ventSSO-ban létrejött a `venttask` nyilvános PKCE kliens (`01a21961-c0cb-72e1-acc1-750d1044823c`; grant `authorization_code` + `refresh_token`; redirect `http://localhost:8070/auth/callback` és `https://task.ventureco.app/auth/callback`; auditálva `client.created`). Teendő: a venttask `.env`-be `VENTSSO_CLIENT_ID=01a21961-c0cb-72e1-acc1-750d1044823c` (titok nem kell; az agent nem szerkeszti a `.env`-et). A trust box SSH-ja most a `84.2.31.202`-t is engedi. (b) **Szervezeti API**: a ventSSO Admin API v1 (`/api/admin/v1`) nem tud mindent, amit a `VentSsoIdentityDirectory` feltételez: nincs `sub` szerinti „a felhasználó szervezetei” lekérdezés, nincs `guest` szerep (csak owner/admin/member), nincs meghívó-végpont, a tag `user_id` egész szám, és minden írás `reason`-t kér. Ez ventSSO-fejlesztés (külön repó, külön kapu, a deploy a tulajdonosé) — döntés kell, hogy az agent megírja-e a ventSSO-ban. Addig a venttask a Fake directoryval fut (`VENTSSO_ORG_API_LIVE=false`). |
| H3 | Wasabi bucket `venttask-prod` (privát, SSE, verziózás, nyilvános hozzáférés tiltva), kulcspár, és **CORS**: `PUT` és `GET` a `https://task.ventureco.app` originről, `Content-Type` fejléccel (a böngésző a presigned URL-re közvetlenül tölt). Env: `FILE_STORAGE_DRIVER=s3`, `FILES_S3_ENDPOINT` = `FILES_S3_PUBLIC_ENDPOINT` = a Wasabi EU végpont, `FILES_S3_PATH_STYLE=false`. Helyben (SeaweedFS a Caddy mögött) kész és tesztelt | M2.2 | nyitott |
| H4 | ventMail: a három tárolt sablon (`venttask_notification`, `venttask_digest`, `venttask_invitation`) felvétele a `docs/api/ventmail-templates.md` szerint, API-kulcs (`VENTMAIL_API_KEY`), feladó-domain (`VENTMAIL_FROM`), `VENTMAIL_LIVE` | M2.4 | nyitott — a ventTask-oldal kész (Null-driverrel fut) |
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
| H19 | GDPR (M1.2 és M1.4 security review): a `view_preferences` és a `my_day_entries` sorai személyhez kötöttek (`sub`) (és a `filter.assignees` mások `sub`-jait is tartalmazza). Workspace- és projekttörléskor cascade-del mennek; **tag eltávolításakor (M3.1) és fióktörléskor** törölni kell őket — az M3.1 és a ventSSO-törlési folyamat (a `user_profiles` GDPR-TODO mellé) teendője | M3.1 | nyitott |
| H20 | Éles Reverb (M1.5, ADR-0012): az éles Caddyben csak `/app/*` → `reverb:8080` (a `/apps` ne legyen kívülről elérhető) (WebSocket ugyanazon az originen), az éles env-ben `REVERB_HOST=reverb`, `REVERB_PORT=8080`, `REVERB_SCHEME=http`, saját `REVERB_APP_KEY/SECRET`, és Horizonban fut a `realtime` supervisor. Helyben (docker/caddy/Caddyfile) kész és tesztelt | élesítés | nyitott |
| H21 | M1 emberi DoD: 5 fős moderált teszt (első task medián ≤ 60 s) és a Lista / Board / task-panel Figma-elfogadása (Playwright-képek: `test-results/shell/`, `npx playwright test`) | M1 utólag | nyitott |
| H22 | venture-ui: a `VtCommandPalette` kapjon fejléc-slotot (a Figma 112:2417 „This workspace / All workspaces” chipjei) és őrizze meg a beírt szöveget újranyitáskor — addig a ventTask csoportokkal mutatja: az aktív workspace elöl, a többi külön | M2.5 után | nyitott |

## Szabály

- `*_LIVE` flaget csak ember billent át, ebben a fájlban dátummal rögzítve.
- Ha egy feladat itt lévő tétel miatt nem fejezhető be: a Null-driverrel kész, a teszt zöld, a
  hiányt ide írod, és a PR leírásában hivatkozol rá.
