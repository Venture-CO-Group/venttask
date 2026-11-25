# Notifications

In-app értesítések, Inbox, beállítások, outbox-kézbesítés, napi összefoglaló; a Mailer kontraktus (ventMail / Null).

**Táblák:** notifications, notification_preferences, notification_outbox, digest_runs
**Fázis:** M2.3, M2.4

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
