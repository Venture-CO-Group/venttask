---
paths:
  - "app/Modules/Tenancy/**"
  - "app/Modules/*/Database/Migrations/**"
  - "database/**"
---
# Bérlőizoláció (ADR-0002, ADR-0003)

- Minden bérlői tábla `workspace_id` oszlopot és RLS-policyt kap — kizárólag a
  `Schema::workspaceTable()` segéddel hozd létre. Platform-szintű tábla csak az allowlistre felvéve.
- Az `app.workspace_ids` listát a szerver számolja a tagságból. Kliens által küldött workspace-lista
  (fejléc, query, body) soha nem kerül be.
- Más workspace erőforrása **404**, soha nem 403.
- A migráció a `pgsql_owner` kapcsolaton fut; az alkalmazás a `venttask_app` szereppel, ami nem
  BYPASSRLS és nem táblatulajdonos. Ezt teszt bizonyítja.
- Az izolációs teszt valódi PostgreSQL-en, nyers SQL-lel is fut. SQLite-on tesztelni tilos.
