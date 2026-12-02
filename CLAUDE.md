# ventTask — projekt-alkotmány

Feladat- és projektkezelő SaaS a Venture családban. task.ventureco.app. Több workspace, öt nyelv.
Az aktuális fázis és scope: PHASE.md.

## Melyik dokumentum dönt
1. CLAUDE.md  2. docs/adr/  3. docs/venttask-specifikacio.md
4. docs/venttask-fejlesztesi-terv.md, docs/venttask-uiux-terv.md, Figma „26 · ventTask"
Vizuális kérdésben a Figma dönt (node-térkép: docs/venttask-uiux-terv.md 3. fejezet).

## Stack
Laravel 12 (PHP 8.3) moduláris monolit app/Modules/<Name> · Vue 3 + TS + Inertia · PostgreSQL 17 ·
Redis + Horizon · Reverb · Meilisearch · Caddy · Docker Compose · Wasabi EU.
UI: @venture/design + @venture/ui — saját design token TILOS.
Login: venture/socialite-ventsso. Saját users/password tábla NINCS.

## Modulok
Platform · Tenancy · Accounts · Projects · Tasks · Fields · Collaboration · Files · Notifications ·
Search · Import · Export · Billing · Localization · Realtime · Api (ADR-0020)
Modul csak Domain\Contracts-on, domain eventen vagy Application\Queries-en át hívhat másikat.

## A tíz nem felülírható szabály
1. Bérlőizoláció RLS-sel: minden bérlői tábla workspace_id + policy. Az app.workspace_ids listát
   KIZÁRÓLAG a szerver számolja a tagságból. Más workspace erőforrása 404. A
   tests/Architecture/TenantIsolationTest valódi PostgreSQL-en fut.
2. Privát projekt és privát task a workspace-en belül is csak a jogosultnak: Policy + scope,
   route-bejáró kontrakt-teszttel.
3. Egy képesség — egy gazda: identitás ventSSO, e-mail ventMail, fizetés ventPay, consent
   ventCookie, scan ventSec. Egyiket sem építjük újra. Minden külső hívás interfész mögött,
   Null-driverrel.
4. Minden destruktív művelet visszavonható (UndoToken) vagy megerősítő dialógust kap — a lista
   zárt: workspace törlése, lomtár ürítése, import elvetése, tag eltávolítása.
5. Minden felhasználói szöveg fordítási kulcs, mind az öt nyelven (en, hu, de, ru, es). Összefűzött
   mondat TILOS. `make check:i18n` pirosra blokkol.
6. Optimista felület: a kliens azonnal mutat, hiba esetén visszaugrik és hibatoastot ad. Néma hiba
   TILOS.
7. Task-módosítás If-Match verzióval; ütközés 409 az aktuális állapottal.
8. Az import idempotens (external_refs), futásonként visszavonható, értesítést nem küld.
9. Fájl: feltöltés presigned URL-re, letöltés mindig attachment, előnézet csak clean állapotban.
10. Entitlement-túllépés soha nem töröl és nem zár ki: csak olvashatóvá tesz.

## Soha ne
- titkot a repóba vagy logba; az Asana-tokent a futás végén túl megtartani
- személyes adatot sima szövegként logba (azonosítót logolj)
- nyers HTML-t tárolni vagy renderelni (Tiptap JSON allowlist)
- üzleti logikát kontrollerbe (Action osztály az egyetlen hely)
- megosztott csomagot (@venture/*) ebből a repóból szerkeszteni
- *_LIVE flaget átbillenteni; Null-drivert élesre cserélni emberi jóváhagyás nélkül
- AI-hívást bekötni az M6.9 asszisztensen és az M7.12 altask-bontáson / összefoglalón kívül (ADR-0016, ADR-0025); ott is csak a `ClaudeAssistant` kontraktuson át, `CLAUDE_LIVE` átbillentése nélkül (a tulajdonos döntése, 2026-12-02)
- scope-ot bővíteni magadtól — ha nincs a specben, kérdezz

## Munkamódszer
Superpowers. „Teszt előbb" → PLAN → jóváhagyás → kis lépések → make check → venture-reviewer
(más kontextus) → RLS, token, jogosultsági mátrix: venture-security 2. reviewer.
make check = pint + larastan 6 + pest (párhuzamos) + vue-tsc + vitest + check:i18n + architektúra-tesztek.

## Konvenciók
ULID · UTC tárolás, felhasználói időzóna megjelenítés · „egész napos" határidő DATE típus ·
strukturált JSON log (workspace_id, request_id, event) · hibaformátum { message, errors, code } ·
Idempotency-Key minden nem-idempotens POST-on · cursor-lapozás · /api/v1.
