# ventTask

Feladat- és projektkezelő SaaS a Venture családban — **task.ventureco.app**.
Saját napom, Lista / Board / Naptár, több workspace, öt nyelv (HU · EN · DE · RU · ES), Asana-import.

| | |
|---|---|
| Specifikáció | [`docs/venttask-specifikacio.md`](docs/venttask-specifikacio.md) |
| UI/UX terv + Figma node-térkép | [`docs/venttask-uiux-terv.md`](docs/venttask-uiux-terv.md) |
| Figma | „Venture Apps — Unified UI v2" → `26 · ventTask` |
| Fejlesztési terv | [`docs/venttask-fejlesztesi-terv.md`](docs/venttask-fejlesztesi-terv.md) |
| Projekt-alkotmány | [`CLAUDE.md`](CLAUDE.md) |
| Aktuális fázis | [`PHASE.md`](PHASE.md) |
| Emberi teendők | [`HUMAN-QUEUE.md`](HUMAN-QUEUE.md) |

## Ez a repó egy overlay

A repó a Venture-réteget tartalmazza (dokumentáció, modulváz, kontraktusok, Docker, CI, szabályok).
A Laravel 12 alap a `bootstrap.sh` futásakor jön létre egy ideiglenes mappában, és
`rsync --ignore-existing`-gel töltődik be: **a repóban lévő fájl mindig nyer**, a Laravel csak a
hiányzókat pótolja.

## Indítás (Mac mini)

Előfeltétel: Docker Desktop fut, Node 22+, `gh` bejelentkezve (a privát Venture-csomagokhoz:
a `@venture-co-group/*` npm-csomagok a GitHub Packagesből jönnek, a token a `NODE_AUTH_TOKEN`-ből
vagy a `gh auth token`-ből — fájlba soha). Ajánlott egy külön, csak `read:packages` jogú token
`NODE_AUTH_TOKEN`-ként; a `gh` teljes jogú tokenje csak végső tartalék.

```bash
make init     # .env, image, függőségek, kulcs, build, 8 konténer egészségesen, migráció, /up
make check    # pint + larastan 6 + pest (architektúra-tesztekkel) + vue-tsc + vitest + check:i18n
```

A `bootstrap.sh` egyszer már lefutott; újra csak `FORCE=1 ./bootstrap.sh`-val kell.

- `/up` — élő-e az app (olcsó élőjel, függőség-ellenőrzés nélkül) · `/health` — egységes Venture health-dokumentum (`application/health+json`: `database`, `redis`, `search`, `queue`; a ventHub olvassa) · `/up/integrations` — a külső gazdák driver-állapota modulonként
  (`Authorization: Bearer $UP_INTEGRATIONS_TOKEN`; üres tokennel mindig 401)

`TRUSTED_PROXIES` élesben is **üres**: a Caddy FastCGI-n (`php_fastcgi`) beszél a PHP-val, így a
`REMOTE_ADDR` az, akit a Caddy lát. Csak konkrét IP / CIDR adható meg; `*`, `/0`, `REMOTE_ADDR`,
`PRIVATE_SUBNETS` értékkel az app nem indul el.
Ha a Caddy elé load balancer kerül (vagy Docker Desktopon a gateway minden klienst egy IP-re fed),
minden kliens egy IP-nek látszik, és az IP-alapú rate limit közös lesz. Ilyenkor a Caddyben
`servers { trusted_proxies static <LB CIDR> }` + `php_fastcgi app:9000 { env REMOTE_ADDR {client_ip} }`
kell — ez deploykor ellenőrizendő (HUMAN-QUEUE H13).

- App: http://localhost:8070
- Reverb: ws://localhost:8071
- Meilisearch: http://localhost:7770
- MinIO (Wasabi-helyettesítő dev-ben, opcionális: `docker compose --profile files up -d`): http://localhost:9071
- Postgres: `localhost:54370` · adatbázis `venttask`

## Munkamódszer

Superpowers. Minden feladat: **teszt előbb** → PLAN → jóváhagyás → kis lépések → `make check` →
`venture-reviewer` (más kontextus) → RLS, szerep-mátrix, Asana-token: `venture-security` 2. reviewer. Draft PR, auto-merge nincs.

A külső függőségek (ventSSO szervezeti API, ventMail, ventPay, ventSec, Wasabi) **Null-driverrel**
indulnak. Élesítés csak emberi döntéssel, a `*_LIVE` flagek átbillentésével — a runner ezeket
soha nem állítja át.
