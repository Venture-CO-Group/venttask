# ADR-0002 — Több workspace és RLS

**Státusz:** elfogadva (Tamás, 2026-11-26, az M0 lezárásával)
**Dátum:** 2026-11-25

## Kontextus

Egy fiók több workspace (ventSSO-szervezet) tagja lehet, eltérő szereppel; a Saját napom, az Inbox és a keresés workspace-eken átível.

## Döntés

Az aktív workspace az URL-ben van (`/w/{slug}`), nem a sessionben. Minden bérlői táblán `workspace_id` + RLS-policy: `workspace_id = ANY(current_setting('app.workspace_ids')::text[])`. Két kontextus: workspace-scoped (egy elem) és személyes-átívelő (a felhasználó aktív tagságai). A listát mindig a szerver számolja a tagságból; a kliens nem befolyásolhatja. Az app DB-szerepe NOBYPASSRLS, nem táblatulajdonos.

## Következmények

Minden új tábla vagy a platform-allowlisten van, vagy policy van rajta (reflexiós teszt). Két böngészőfül két workspace-szel nem zavarja egymást.
