# Helyi fejlesztés (Mac mini)

## Első indítás
`./bootstrap.sh` → `make up` → `make migrate` → `make check`. A workerek (Horizon, scheduler,
Reverb) külön profilban vannak: `docker compose --profile workers up -d`.

## Portok
App 8070 · Reverb 8071 · Postgres 54370 · Redis 63770 · Meilisearch 7770 · MinIO 9070 / 9071.
A portok a `.env` `HOST_PORT_*` változóival átállíthatók, ha egy másik Venture-repó ütközik.

## Adatbázis-szerepek
- `venttask_owner` — migrációk, táblák tulajdonosa (`make migrate` ezzel fut)
- `venttask_app` — az alkalmazás, NOBYPASSRLS; minden kérés `SET LOCAL app.workspace_ids` alatt
- `venttask_test` adatbázis a Pesthez, ugyanezekkel a szerepekkel

## Null-driverek
Hitelesítő adatok nélkül minden fut: ventSSO szervezeti API → `FakeIdentityDirectory`, ventMail →
`NullMailer` (logba ír), ventPay → `NullBilling` (Team entitlementek), ventSec → `NullScanner`
(`unscanned`), fájlok → `fake` vagy MinIO. Élesítés: `HUMAN-QUEUE.md`.

## Gyakori hibák
- `port is already allocated` → írd át a `HOST_PORT_*` értéket a `.env`-ben.
- Postgres-szerepek hiányoznak → az init-szkriptek csak üres volume-on futnak: `docker compose down -v`.
