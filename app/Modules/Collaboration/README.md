# Collaboration

Kommentek, reakciók, említések, aktivitás-idővonal; M6.6: projekt-üzenetek (E1) és projekt-doksik / wiki (E2).

**Táblák:** comments (task- vagy bejegyzés-komment: `task_id` / `post_id`, pontosan egy), comment_reactions, mentions, activities, project_posts, post_reactions, project_docs, project_doc_versions
**Fázis:** M2.1, M6.6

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
