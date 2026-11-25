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

Előfeltétel: Docker Desktop fut, Node 22+, `gh` bejelentkezve (a privát Venture-csomagokhoz).

```bash
./bootstrap.sh
make up
make migrate
make check
```

- App: http://localhost:8070
- Reverb: ws://localhost:8071
- Meilisearch: http://localhost:7770
- MinIO (Wasabi-helyettesítő dev-ben): http://localhost:9071 · `venttask` / `venttask-secret`
- Postgres: `localhost:54370` · adatbázis `venttask`

## Munkamódszer

Superpowers. Minden feladat: **teszt előbb** → PLAN → jóváhagyás → kis lépések → `make check` →
coderabbit (+ aikido + nightvision, ha auth / jogosultság / fájl / import / webhook) → RLS,
szerep-mátrix, Asana-token: `venture-security` 2. reviewer. Draft PR, auto-merge nincs.

A külső függőségek (ventSSO szervezeti API, ventMail, ventPay, ventSec, Wasabi) **Null-driverrel**
indulnak. Élesítés csak emberi döntéssel, a `*_LIVE` flagek átbillentésével — a runner ezeket
soha nem állítja át.
