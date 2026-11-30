# Notifications

In-app értesítések, Inbox, beállítások, outbox-kézbesítés, napi / heti összefoglaló; a Mailer kontraktus
(ventMail / Null); böngésző-push (M6.7): a PushSender kontraktus (VAPID / Null, `WEB_PUSH_LIVE`), payload
nélküli ébresztés, a service worker a `PushLines` soraiért jön vissza.

**Táblák:** notifications, notification_deliveries (`email` / `push`), notification_preferences, notification_mutes,
digest_runs, push_subscriptions (platform-szintű, sub-ra kulcsolva)
**Fázis:** M2.3, M2.4, M6.7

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
