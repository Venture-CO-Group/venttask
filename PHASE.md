# PHASE — M0 · Alap

**Cél:** be lehet lépni ventSSO-val, workspace-t létrehozni és váltani; az adatbázis bizonyíthatóan
izolál; a felület öt nyelven tud megszólalni; a shell a Figma szerint renderel. Üzleti funkció még
nincs.

**Scope-on kívül ebben a fázisban:** projekt, task, board, komment, fájl, értesítés, import,
számlázás. Ha egy feladat ezekbe nyúlna, állj meg és kérdezz.

## Csomagok

| # | Csomag | Prompt | Gate | Állapot |
|---|---|---|---|---|
| M0.1 | Tények és előfeltételek (nem kód) | — | Tamás | ⏳ HUMAN-QUEUE H1–H6 |
| M0.2 | Repó, konténerek, CI | `docs/prompts/M0.2-skeleton.md` | venture-reviewer | ✅ kész (PR #1, 2026-11-26) |
| M0.3 | ventSSO, több workspace, RLS | `docs/prompts/M0.3-identity-tenancy.md` | venture-security | ✅ kész (PR #2, 2026-11-26) |
| M0.4 | i18n-váz öt nyelvvel | `docs/prompts/M0.4-i18n.md` | venture-reviewer | ✅ kész (PR #3, 2026-11-27) |
| M0.5 | Design-alap és shell (+ PR a venture-design / venture-ui repóban) | `docs/prompts/M0.5-design-shell.md` | /mockup-verify | ✅ kész (PR #5, design#12–13, ui#21, 2026-11-26); a Figma /mockup-verify H2-re vár |
| M0.6 | Primitívek: ULID, idempotencia, outbox, audit, UndoToken | `docs/prompts/M0.6-primitives.md` | venture-security | ✅ kész (PR #4, 2026-11-27) |

## Definition of Done (M0)

- [ ] `make init` tiszta gépen végigfut; minden konténer egészséges
- [ ] CI blokkol pirosra (pint, larastan 6, pest, vue-tsc, vitest, check:i18n)
- [ ] RLS-izoláció nyers SQL-lel bizonyítva — workspace-scoped és személyes-átívelő kontextusban is
- [ ] ventSSO-login és workspace-váltás végig megy (FakeIdentityDirectory-val is)
- [ ] `check:i18n` zöld mind az öt nyelven
- [ ] a shell és a toast a Figma szerint (1440×900, 390×844; en + de + ru)
- [ ] ADR-0001…0013 a `docs/adr/` alatt, a 0002 / 0005 / 0008 elfogadva

A fázis végén: tag `m0`, ez a fájl átáll **M1**-re a `BACKLOG.md` alapján.

**Állapot (2026-11-26):** minden kódcsomag kész. A `m0` tag a tulajdonosra vár: ADR-0002 és
0008 jóváhagyása, H2 (ventSSO OIDC kliens → böngészős belépés, /mockup-verify, pszeudo-bejárás).
A tulajdonos utasítására (HUMAN-QUEUE nem blokkol) az M1.1 közben elindult.
