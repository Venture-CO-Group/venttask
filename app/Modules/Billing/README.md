# Billing

Entitlement-tükör a ventPay-ből, használat-számlálók; a Billing kontraktus (ventPay / Null).

**Táblák:** subscriptions_mirror, entitlements, usage_counters
**Fázis:** M5.1

## Határok

Más modul ezt a modult csak a `Domain\Contracts`, a `Domain\Events` és az `Application\Queries`
névtéren át érheti el. `Infrastructure`, `Http`, `Application\Actions` és `Database` belső —
a `tests/Architecture/ModuleBoundariesTest.php` védi.

## Rétegek

| Mappa | Mi van benne |
|---|---|
| `Domain/Contracts` | interfészek, amiket más modulok vagy driverek használnak |
| `Domain/Events` | domain eventek (outboxon át publikálva) |
| `Application/Actions` | üzleti logika — az egyetlen hely; kontroller nem tartalmaz logikát |
| `Application/Queries` | olvasó lekérdezések, más modul is hívhatja |
| `Http` | kontrollerek, request-validáció, Inertia-válaszok |
| `Infrastructure` | driverek (élő + Null/Fake), külső kliensek |
| `Database/Migrations` | a modul migrációi; bérlői tábla csak `Schema::workspaceTable()`-lel |
| `Tests` | a modul tesztjei (Pest) |
