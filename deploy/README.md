# ventTask — éles üzem: biztonsági követelmények (HUMAN-QUEUE H32)

Ezt az alkalmazás maga adja, minden válaszon (`SecurityHeaders` middleware, a hibaoldalakon is):
Content-Security-Policy (csak saját origin, a saját WebSocket és a fájltároló presigned végpontja;
`frame-ancestors 'none'`, `object-src 'none'`, inline script nincs), `X-Frame-Options: DENY`,
`X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`, és
https-en élesben HSTS. A products-edge `security_headers` snippetje szintén HSTS-t ad — a kettő egyezik.
CSP-t az edge NE tegyen a ventTask elé (két CSP fejléc metszetként hat).

## Az éles deploy-stack ezek szerint épül

| Tétel | Követelmény |
|---|---|
| Edge (Caddy) | `import security_headers`; `/app/*` → Reverb (`reverb:8080`); a `/apps` (Reverb szerver-API) kívülről **nem** elérhető; `/sw.js` és `/manifest.webmanifest`: `Cache-Control: no-cache`; `/build/*`: `Cache-Control: public, max-age=31536000, immutable` |
| Env | `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE` üresen hagyva (élesben magától `true`), `REVERB_ALLOWED_ORIGINS=task.ventureco.app`, `INERTIA_DEVTOOLS_ENABLED` üres |
| Fájltároló (M6.0 B10, H3) | **egy env-család: `FILES_S3_*`** — `FILE_STORAGE_DRIVER=s3`, `FILES_S3_ENDPOINT` = `FILES_S3_PUBLIC_ENDPOINT` = `https://s3.eu-central-2.wasabisys.com` (a CSP `connect-src` / `img-src` ebből engedi a feltöltést és az előnézetet), `FILES_S3_REGION=eu-central-2`, `FILES_S3_BUCKET=venttask-prod`, `FILES_S3_PATH_STYLE=true`, `FILES_S3_KEY` / `FILES_S3_SECRET`. A régi `WASABI_*` nevek elavult aliasok (figyelmeztető log): nevezd át őket. Az `init-env.sh` a `secrets.env` `FILES_S3_KEY` / `FILES_S3_SECRET` kulcsaiból írja az s3-konfigot, nélkülük `off`. Ellenőrzés: `docker compose -f compose.prod.yml exec app php artisan venttask:files:check` (driver, konfig, bucket, presign, CORS-preflight az `APP_URL` originről, CSP) |
| `dev.*` | soha nem `APP_ENV=local` (az Inertia DevTools és a Horizon-kapu ott nyitna); `noindex` + Basic Auth |
| Meilisearch | külön motor élesnek és devnek, vagy legalább külön master key; a ventTask csak a saját `production_*` indexeit látó, szűkített keresőkulccsal ír tenant tokent (H23) |
| Adatbázis-szerepek | az owner (`DB_OWNER_*`, RLS fölött áll) csak a scheduler és a migrate konténer env-jében; az `app`, `horizon`, `reverb` konténer csak az app-szerepet kapja |
| Titkok | `VENTTASK_TOKEN_KEK` (H28), ventMail / ventSec / ventSSO kulcsok csak a szerveren generálva, `.env` 600 |
| APP_KEY-rotáció (ADR-0017) | az `APP_KEY` titkosítja az űrlap-, ICS-, inbound- és push-titkok újramutatható másolatát és a sessiont. Rotációkor az új kulcs az `APP_KEY`-be, a régi az `APP_PREVIOUS_KEYS`-be (vesszővel elválasztva, legújabb elöl) — a régi kulccsal titkosított értékek így olvashatók maradnak; a régi kulcsot csak akkor vedd ki, ha minden ilyen titkot újrageneráltak. A `VENTTASK_TOKEN_KEK` (harmadik fél tokenjei) külön kulcs: kulcsgyűrű (`VENTTASK_TOKEN_KEKS`, `VENTTASK_TOKEN_KEK_ACTIVE`), rotációja `secrets:rewrap` + `secrets:kek-status` (ADR-0019, runbook: `docs/runbooks/deploy.md` „KEK-rotáció”) |
| Nyilvános űrlap (M6 záró review) | `VENTTASK_FORM_STAMP_GRACE_UNTIL`: annál a deploynál, amely az oldal-időbélyeget kötelezővé tette, egyszer állítsd a deploy ideje + 1 nap ISO-időpontra (a korábban kiszolgált oldalak még beküldhetők), utána üres. A scheduler 5 percenként törli a befejezetlen űrlap-feltöltéseket (`files:purge --form-uploads`) |
| ventSSO-webhook | élesítéskor a ventSSO Admin → Webhooks alatt **globális** végpont `https://task.ventureco.app/hooks/ventsso`, események: `user.deleted`, `organization.member.removed`, `organization.member.role_changed`; a `whsec_…` titok a `VENTSSO_WEBHOOK_SECRET`-be (üresen a végpont 404) |
| Mentés | a `venttask` DB-t a products-gép éjszakai mentése magától felveszi; heti visszaállítás-próba: `systemctl enable --now restore-test-pg@venttask.timer` (venture-infra) |

## Deploy-készlet (products box, `/srv/apps/venttask`)

| Fájl | Szerep |
|---|---|
| `compose.prod.yml` | app (php-fpm), web (Caddy, statikus + FastCGI), horizon, scheduler (owner-szereppel), reverb, redis, meilisearch, ops/publish egyszeri konténerek |
| `web.Caddyfile` | a `web` konténer konfigja |
| `task.caddy` | a products-edge oldala: `add-site.sh task.ventureco.app task.caddy` |
| `init-env.sh` | egyszer: `.env` (app-szerep) és `owner.env` a `db*.env`-ből és a `secrets.env`-ből (a többi Venture-szolgáltatás által kiadott titkok; ha benne van a `FILES_S3_KEY` + `FILES_S3_SECRET`, a fájltároló is: `FILE_STORAGE_DRIVER=s3`), a saját titkok itt generálódnak; érték soha nem íródik ki |
| `deploy.sh <tag>` | pull → public/ a web-kötetbe → redis/meili → migráció owner-rel → app-szerepek → keresőindex-beállítások → `/up` |
