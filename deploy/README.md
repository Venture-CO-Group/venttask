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
| Env | `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE` üresen hagyva (élesben magától `true`), `REVERB_ALLOWED_ORIGINS=task.ventureco.app`, `INERTIA_DEVTOOLS_ENABLED` üres, `FILES_S3_PUBLIC_ENDPOINT` = a Wasabi végpont (a CSP ebből engedi a feltöltést) |
| `dev.*` | soha nem `APP_ENV=local` (az Inertia DevTools és a Horizon-kapu ott nyitna); `noindex` + Basic Auth |
| Meilisearch | külön motor élesnek és devnek, vagy legalább külön master key; a ventTask csak a saját `production_*` indexeit látó, szűkített keresőkulccsal ír tenant tokent (H23) |
| Adatbázis-szerepek | az owner (`DB_OWNER_*`, RLS fölött áll) csak a scheduler és a migrate konténer env-jében; az `app`, `horizon`, `reverb` konténer csak az app-szerepet kapja |
| Titkok | `VENTTASK_TOKEN_KEK` (H28), ventMail / ventSec / ventSSO kulcsok csak a szerveren generálva, `.env` 600 |
| ventSSO-webhook | élesítéskor a ventSSO Admin → Webhooks alatt **globális** végpont `https://task.ventureco.app/hooks/ventsso`, események: `user.deleted`, `organization.member.removed`, `organization.member.role_changed`; a `whsec_…` titok a `VENTSSO_WEBHOOK_SECRET`-be (üresen a végpont 404) |
| Mentés | a `venttask` DB-t a products-gép éjszakai mentése magától felveszi; heti visszaállítás-próba: `systemctl enable --now restore-test-pg@venttask.timer` (venture-infra) |

## Deploy-készlet (products box, `/srv/apps/venttask`)

| Fájl | Szerep |
|---|---|
| `compose.prod.yml` | app (php-fpm), web (Caddy, statikus + FastCGI), horizon, scheduler (owner-szereppel), reverb, redis, meilisearch, ops/publish egyszeri konténerek |
| `web.Caddyfile` | a `web` konténer konfigja |
| `task.caddy` | a products-edge oldala: `add-site.sh task.ventureco.app task.caddy` |
| `init-env.sh` | egyszer: `.env` (app-szerep) és `owner.env` a `db*.env`-ből és a `secrets.env`-ből (a többi Venture-szolgáltatás által kiadott titkok), a saját titkok itt generálódnak; érték soha nem íródik ki |
| `deploy.sh <tag>` | pull → public/ a web-kötetbe → redis/meili → migráció owner-rel → app-szerepek → keresőindex-beállítások → `/up` |
