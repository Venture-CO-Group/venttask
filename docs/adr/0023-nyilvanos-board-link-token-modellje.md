# ADR-0023 — Nyilvános, csak olvasható board-link: token-modell

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a „privát projektre nincs nyilvános link” alapértéket a tulajdonos 2026-12-01-én
jóváhagyta; a többi kötegelt jóváhagyásra (M7.0)
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.9](../plans/M7-terv.md) · **Figma:** M7.9 `167:26634`
(<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=167-26634>)

## Kontextus

A spec 20.1 D6 nyitott döntése: nyilvános, csak olvasható board-megosztás linkkel (M7). A link
bejelentkezés nélkül, minden workspace-scope-on kívül nyílik meg, tehát az RLS (1. szabály) a
megszokott tagság-alapú úton nem engedné az olvasást. Hasonló, már élő minta: a nyilvános űrlap
(`/f/{token}`, `venttask_form_for_token()` SECURITY DEFINER függvény, H58). A link szivároghat
(képernyőkép, továbbított link, Referer), ezért a kitett adatnak a lehető legkevesebbnek kell lennie.

## Döntés

- **Capability URL:** `/b/{token}`, a web-csoporton kívül (session, cookie, CSRF nélkül), mint a `/f/*`.
  A token 32 véletlen bájt, base64url.
- **Tárolás:** `public_board_links` bérlői tábla — `token_hash` (SHA-256, char 64, unique) a kereséshez, és
  `token_enc` APP_KEY-es másolat, hogy a projekt adminja a linket újra megnézhesse (ADR-0017: a ventTask
  adja ki, csak a ventTaskon belül ér valamit, bármikor újragenerálható). Projektenként legfeljebb egy
  aktív link.
- **Feloldás:** SECURITY DEFINER `venttask_board_for_token(p_token_hash)` (a PUBLIC-tól visszavont
  joggal), amely csak akkor ad vissza (workspace, projekt, opciók) hármast, ha a link nincs visszavonva,
  a projekt nem privát, nincs sem lomtárban, sem archiválva, a workspace nincs törölve, és a
  workspace-szintű kapcsoló engedi. Bármelyik feltétel elestével a link 404 (visszaállításkor újra él). A vetület ezután a feloldott workspace scope-jában, a függvény
  eredményére szűkítve olvas.
- **Allowlistes vetület, csak olvasható:** szekció, task-cím, kész-jelzés, és az `options` szerint
  opcionálisan határidő (`show_due`), címke (`show_labels`), felelős (`show_assignees`, alapból ki, és
  akkor is csak monogram). **Soha nem kerül ki:** leírás, komment, fájl, egyedi mező, e-mail-cím, `sub`,
  belső azonosító (a task ULID-je sem), privát task. A vetületnek saját Resource-a van, a `/v1`
  Resource-t nem használja újra (nem szivároghat bele később bővülő mező).
- **Privát projekt kizárva** (tulajdonosi döntés): link nem hozható létre; ha a projekt később priváttá
  válik, a link azonnal 404.
- **Ki kezeli:** a projekt-admin (és a workspace owner / admin) — `board_link.create`; a workspace admin
  egy kapcsolóval a workspace-ben minden nyilvános linket letilthat.
- **Visszavonás és újragenerálás:** az újragenerálás a régi tokent azonnal érvényteleníti (404). A
  kikapcsolás megerősítéssel és Visszavonás-toasttal megy (4. szabály).
- **Védelmek:** 60 kérés / perc / IP; `X-Robots-Tag: noindex`, `Cache-Control: no-store`,
  `Referrer-Policy: no-referrer` (az appban és az edge-snippetben is, mint a `/f/*`-nál); ismeretlen,
  cserélt és visszavont tokenre **egységes 404** (időzítésben sem különböztethető meg); a token soha nem
  kerül logba (a Caddy access logban a `/b/*` útvonal redaktálva, mint a `/f/*`).
- **Saját kis bundle:** a nyilvános oldal nem tölti be az app fő chunkjait, nincs benne Reverb-kapcsolat.
- **Entitlement:** a számlázásig fails-open (tulajdonosi döntés 2026-12-01); túllépéskor (10. szabály) új
  link nem hozható létre, a meglévő marad.

## Következmények

- Új tábla és függvény; TenantIsolation az új táblán, a függvény a forms-migráció mintájára.
- HUMAN-QUEUE: venture-infra edge-szabály (`/b/*` no-referrer, access log redaktálás); ÁSZF: a nyilvános
  link feltételei.
- Tesztek: enumeráció- és tokenszivárgás-teszt (spec 23.10), allowlist-teszt (a leírás, a komment és a
  privát task nem jelenik meg), újragenerálás → régi 404, privát projekt → 404, WCAG mindkét témán.
- Backlog: nyilvános link mentett nézetre vagy Timeline-ra, jelszavas link.

## Elvetett alternatívák

- **Csak hash, újramutatás nélkül:** a projekt adminja nem tudná újra kimásolni a linket, csak
  újragenerálni — a már kiküldött linkek emiatt feleslegesen halnának.
- **RLS-kivétel (anonim policy) a SECURITY DEFINER függvény helyett:** a bérlői táblákon nyitna rést, a
  meglévő minta szűkebb.
- **Privát projekt linkje a tagok tudtával:** a 2. szabály szellemével ellentétes.
- **Valós idejű frissítés a nyilvános oldalon:** új nyilvános csatorna-felület; elég az újratöltés.

## Megvalósítás (M7.9, 2026-12-02)

- **Séma:** `public_board_links` (`token_hash` char 64 unique, `token_encrypted` — a meglévő űrlap- és
  naptár-token oszlopnevével, nem `token_enc` —, `options` jsonb CHECK-kel, `version`, `revoked_at`;
  részleges unique index: projektenként egy élő link) és `workspaces.public_board_links` (alapból `true`).
  A `venttask_board_for_token()` a link (élő), a projekt (`visibility = 'workspace'`, nem lomtárban, nem
  archivált), a workspace (nem törölt, kapcsoló be) feltételeit egy lekérdezésben nézi; minden token —
  a rossz alakú is — ugyanazzal az egy lekérdezéssel megy (időzítésben sem különböző 404).
- **Visszavonás:** az újragenerálás és a kikapcsolás a sort `revoked_at`-tel zárja, és Visszavonás-tokent
  ad (a naptár-feed mintája, `RestorePublicBoardLink`); a visszavont sor 10 perc után a projekt következő
  linkírásakor törlődik. **Megerősítő dialógus nincs** (CLAUDE.md 4. szabály: a lista zárt) — a Figma
  `177:27919` és a fenti „megerősítéssel” itt a szabály javára tér el (HUMAN-QUEUE H79).
- **Vetület:** `PublicBoard` query (felső szintű taskok, max. 1000, a projekt sorrendjében), saját
  `PublicBoardResource` allowlist; monogram az `Accounts` `ProfileNames`-ből, a név soha nem kerül ki;
  címke-szín csak a 8 `app/*` tokenből. A szöveg szerveroldalon (Blade, `publicboard.json`, Intl-dátum),
  saját `public-board.css` / `public-board.ts` (≈1,3 kB) — a kliens csak a témát, a relatív időt és a
  telefonos összecsukást intézi.
- **Review (2026-12-02):** archivált projektnek nem készül link (422 `board_link_archived`); az élve maradt, de
  most nem nyíló („alvó”) link a dialógusban látszik (`dormant`), és kikapcsolható; a visszavont sorokat
  a `boards:prune` óránként törli; a címkék egy szűk lekérdezésből (`Labels::ofTasks`), a tábla
  lekérdezésszáma nem nő a taskokkal; a lapon a workspace neve is megjelenik (Figma).
- **Priváttá tett projekt (tulajdonosi döntés, 2026-12-02):** a projekt élő linkje a láthatóság-váltás
  tranzakciójában **végleg visszavonódik** (szinkron `ProjectMadePrivate` domain-esemény a Projects
  modulból, a Tasks `ManagePublicBoardLinks::revokeForPrivateProject` hallgatja; audit
  `public_board.revoked_private`, szereplő `system:board-link`, Visszavonás nélkül) — ha a projekt később
  újra workspace-láthatóságú, a régi link nem éled újra. Az archiválás és a lomtár ezzel szemben
  „alvó” állapot marad: 404, visszaállítás után a link újra él (a fenti „visszaállításkor újra él” már
  csak erre a kettőre és a workspace-kapcsolóra vonatkozik).
- **Entitlement:** `public_board_links.enabled` (alapból `true`, fails-open); hiányában új link és
  újragenerálás 402 `board_link_not_in_plan`, a meglévő link működik.
