# PHASE — M1 · A mag

**Cél:** egy csapat felvesz, rendez, kipipál; a Saját napom él. Komment, fájl, értesítés még nincs.

**Scope-on kívül ebben a fázisban:** komment, fájl, értesítés, keresés (⌘K), import, export,
számlázás, tagkezelés. Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

## Csomagok

| # | Csomag | Prompt | Gate | Állapot |
|---|---|---|---|---|
| M1.1 | Projektek, szekciók, taskok, `project_tasks`, tört indexű `position`, lomtár | `docs/prompts/M1.1-projects-tasks.md` | venture-reviewer | ✅ kész (PR #6, 2026-11-26) |
| M1.2 | Lista és Board (húzás, tömeges sáv, WIP, szűrő/rendezés) | `docs/prompts/M1.2-list-board.md` | Playwright + Figma | ✅ kód kész (2026-11-26); a Playwright-kapu és a Figma-összevetés a böngészős belépésre vár (H2a: a kliens él, `.env` kell) |
| M1.3 | Task-panel, választók | `docs/venttask-fejlesztesi-terv.md` 7. fejezet | Playwright | ✅ kód kész (2026-11-26); leírás/komment/fájl/aktivitás M2, jelenlét M1.5; Playwright a belépésre vár |
| M1.4 | Saját napom (átívelő), gyors felvétel, QuickAddParser öt nyelven | `docs/prompts/M1.4-my-day-quick-add.md` | venture-security | ✅ kód kész (2026-11-26); napi összefoglaló e-mail (ventMail) M2.4; Playwright a belépésre vár |
| M1.5 | UndoToken mindenhol, Reverb, jelenlét, offline sor | `docs/venttask-fejlesztesi-terv.md` 7. fejezet | venture-reviewer | — |

## Definition of Done (M1)

- [ ] első task medián ≤ 60 s (5 fős moderált teszt — HUMAN-QUEUE)
- [ ] Lista / Board / task-panel a Figma szerint
- [ ] Undo minden destruktív műveleten
- [ ] két kliens között élő szinkron
- [ ] az átívelő Saját napom izolációs tesztje zöld
- [ ] a gyors felvétel öt nyelven
- [ ] `make check` zöld

A fázis végén: tag `m1`, ez a fájl átáll **M2**-re a `BACKLOG.md` alapján.

## Előző fázis

**M0 · Alap — lezárva (tag `m0`, 2026-11-26, Tamás jóváhagyásával).** PR #1–#5; ADR-0002, 0003,
0005, 0008 elfogadva. Nyitva maradt a HUMAN-QUEUE H2 (ventSSO OIDC kliens és szervezeti API):
amíg nincs, a böngészős belépés, a shell /mockup-verify-a és a Playwright-bejárások `test.fixme`.
