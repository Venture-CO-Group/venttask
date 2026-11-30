# E2E (Playwright)

Valódi böngésző, valódi ventSSO-belépés (`auth.setup.ts`) a helyi `https://localhost:8443` címen.

- **Futtatás:** `npx playwright test` (a stack fusson: `docker compose up -d` és a fájlokhoz `docker compose --profile files up -d s3`, `.env`-ben `FILE_STORAGE_DRIVER=s3`; előtte `npx vite build`).
- **Fiók:** a teszt-fiók adatai a gitignore-olt `.env.e2e`-ben (`E2E_SSO_EMAIL`, `E2E_SSO_PASSWORD`),
  vagy ugyanezek környezeti változóként. A jelszó soha nem kerül a repóba vagy logba.
- **Rate limit:** a dev stack (`docker-compose.yml`, `app` és `horizon`) `VENTTASK_THROTTLE_MULTIPLIER=20`-szal
  indul, így a route-ok `throttle:N,M` korlátja helyben ×20 — az egy fiókkal futó csomag nem kap 429-et.
  Csak `APP_ENV=local` mellett hat; élesen és a Pest-futásban mindig a leírt korlát él
  (`tests/Feature/Platform/ThrottleMultiplierTest.php`). Felülírás: `VENTTASK_THROTTLE_MULTIPLIER=1 docker compose up -d app`.
- **Sorban fut** (`workers: 1`): egy fiók, a nyelve profilbeállítás.
- **Nyelvek:** a fő folyamatok en, hu, de, ru és es nyelven; a shell en, de, ru nyelven 1440×900 és
  390×844 felbontáson (képernyőképek: `test-results/shell/`, a Figma-összevetéshez).
- **Adat:** a fiók meglévő workspace-eit használja újra (ingyenes fiók: legfeljebb 3); minden
  folyamat a saját projektjét és taskjait a végén lomtárba teszi (`support/app.ts` → `cleanUp`).
- **Pszeudo-nyelv:** `pseudo-locale.spec.ts` minden oldalt `?locale=xx`-szel bejár.
- **Artefaktok:** a `test-results/`, `playwright-report/` és `tests/e2e/.auth/` soha nem tölthető fel CI-artefaktként
  (session-süti, a fiók neve a képernyőképeken). A setup lépésről nincs trace / képernyőkép.
