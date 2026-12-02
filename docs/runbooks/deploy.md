# Telepítés (Products box)

Az M5-ben készül el. Irány: GitHub Actions → GHCR image → Products box, Docker Compose, Caddy
TLS a `task.ventureco.app`-ra, saját PostgreSQL-adatbázis és szerepek, napi dump Wasabi EU
Object Lock bucketbe, heti visszaállítás-teszt.

## Lépések telepítéskor (eddig ismert)

- `php artisan migrate --database=pgsql_owner --force`
- `php artisan search:reindex` — Meilisearch-indexek és beállításaik (idempotens; ADR-0014).
  Éles env: `SCOUT_DRIVER=meilisearch`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY` (master/admin kulcs,
  csak szerveren), `SEARCH_INDEX_PREFIX=production_`.

## Workspace azonnali, végleges törlése (M6.12, csak vészhelyzetben)

A tulajdonos a felületen töröl (Beállítások · Általános → Veszélyzóna; 30 nap export / visszaállítás, utána a
napi `workspaces:purge-deleted` töröl). Ha mégis azonnal kell:

    docker compose -f compose.prod.yml exec app php artisan workspaces:purge <slug> --now --confirm=<slug> --reason="<ticket-azonosító>" [--operator=<operátor-azonosító>]

- `--reason`: **csak a ticket azonosítója** (pl. `SUP-1234`) — név, e-mail cím vagy más személyes adat nem
  kerülhet bele, mert az append-only audit-naplóba íródik (24 hónap).
- `--operator`: az operátor azonosítója (nem a neve); ha elmarad, az OS-felhasználó kerül az auditba.
- Félbeszakadt futás után a workspace már nem állítható vissza; a napi job befejezi, vagy futtasd újra.
- Előfeltétel (H72): a Wasabi éles kulcsán `s3:ListBucketVersions` és `s3:DeleteObjectVersion` jog, a
  bucketen nincs Object Lock — különben a verziók nem törölhetők, és a purge hibával megáll.

## KEK-rotáció — a lepecsételt tokenek kulcsa (M7.1, ADR-0019)

A harmadik fél tokenjei (Google refresh token: `oauth_connections.refresh_token_sealed`, Asana-token:
`import_runs.token_sealed`) a `VENTTASK_TOKEN_KEK*` kulcsgyűrű alatt vannak. A gyűrű: a régi
`VENTTASK_TOKEN_KEK` a **`k0`**; új kulcs a `VENTTASK_TOKEN_KEKS`-be kerül `kid:base64` alakban
(vesszővel elválasztva, kid = 1–16 jel `a–z0–9`); az új titkok a `VENTTASK_TOKEN_KEK_ACTIVE` kulccsal
pecsételődnek (alap: `k0`). Rossz gyűrű (hibás bejegyzés, rövid kulcs, egy kid két értékkel, az aktív kid
hiányzik) → a pecsételő „nincs beállítva”: semmi nem pecsételődik, semmi nem nyílik — ezért minden lépés
után `secrets:kek-status`.

Kulcs és token soha nem jelenik meg a képernyőn, a shell-előzményben vagy a logban. A két parancs az owner
szerepet kéri (minden workspace sorai), ezért az `ops` konténerben fut — a Horizon csak az app szerepet
ismeri. Leállás nem kell. A példa a `k0` → `k1` cserét mutatja; a következő rotáció `k2`, és így tovább.

    cd /srv/apps/venttask
    dc() { docker compose -p venttask -f compose.prod.yml "$@"; }

1. **Kiinduló állapot:** `dc --profile ops run --rm ops artisan secrets:kek-status` — kilépési kód 0, a
   gyűrű `k0`, aktív `k0`. Az első éles futásnál vesd össze a darabszámokat egy közvetlen
   `select count(*) … where <oszlop> is not null`-lal (owner szereppel) a két táblán — egyezniük kell.
   (Élesben ellenőrizve 2026-12-02: az `import_runs` RLS-e nem FORCE, az `oauth_connections`-ön nincs
   RLS, így az owner szerep minden sort lát.) Legyen friss adatbázis-mentés. A `secrets:rewrap` minden
   valódi (nem próba-) futása egy `secrets.rewrapped` audit-sort ír (szereplő `ops`, `--operator` vagy az
   OS-felhasználó, aktív kid, oszloponkénti számok, a hibás sorok azonosítói); add meg az
   `--operator=<azonosító>`-t (nem nevet).
2. **Új, frissen generált kulcs a titoktárba (a szerver `.env`-jébe), kiírás nélkül** — soha ne egy
   meglévő kulcs másolata (ugyanaz a kulcs két kid alatt → a gyűrű használhatatlan). A `.env` 600-as jogú
   marad, a meglévő `VENTTASK_TOKEN_KEKS` érték megmarad, az új bejegyzés hozzáfűződik (a sorban ne legyen
   idézőjel és záró vessző):

       umask 077
       KEY="$(head -c 32 /dev/urandom | base64)"
       CUR="$(sed -n 's/^VENTTASK_TOKEN_KEKS=//p' .env)"
       { grep -v '^VENTTASK_TOKEN_KEKS=' .env; printf 'VENTTASK_TOKEN_KEKS=%s\n' "${CUR:+$CUR,}k1:$KEY"; } > .env.new
       mv .env.new .env; unset KEY CUR

   A kulcs offline másolata a tulajdonos jelszókezelőjébe kerüljön úgy, hogy közben nem jelenik meg a
   terminálon (a jelszókezelő CLI-jének stdin-jére irányítva a `.env` sorából).
3. **A gyűrű minden folyamatnál:** előbb `dc --profile ops run --rm ops artisan secrets:kek-status` (az
   `ops` konténer frissen olvassa a `.env`-et): gyűrű `k0, k1`, aktív még `k0`, kilépési kód 0 — ha nem,
   javítsd a `.env`-et, mielőtt bármit újraindítasz. Utána `dc up -d --wait` (minden `.env`-et olvasó
   szolgáltatás újraindul). Így minden folyamat nyitja a `k1`-et, mielőtt
   bárki azzal pecsételne.
4. **Aktiválás:** a `.env`-ben `VENTTASK_TOKEN_KEK_ACTIVE=k1` (ugyanígy: `grep -v` + hozzáfűzés), majd
   előbb `secrets:kek-status` az `ops` konténerben (aktív `k1`), aztán `dc up -d --wait`. Az új tokenek innentől `k1`-gyel pecsételődnek.
5. **Próbafutás:** `dc --profile ops run --rm ops artisan secrets:rewrap --dry-run` — minden sort
   újracsomagol és teljes `open()`-nel ellenőriz, de nem ír; `0 failed` kell.
6. **Újracsomagolás:** `dc --profile ops run --rm ops artisan secrets:rewrap` — 500-as kötegek, haladás a
   kimeneten. Csak az adatkulcsot csomagolja át (a titkosított token és az aad nem változik), soronként
   tranzakcióban, csak sikeres ellenőrzés után ír; a közben megváltozott sor kimarad (a következő futás
   felveszi). Bármikor megszakítható és újraindítható. Ha `failed` > 0: azok a sorok a régi kid-en
   maradnak, az azonosítóik a `secrets.rewrap_failed` logban — ilyenkor a `k0` NEM vehető ki; vizsgáld
   meg őket (sérült vagy más sorról másolt érték), a token a felhasználó újracsatlakozásával pótolható.
7. **Ellenőrzés:** `secrets:kek-status` — minden oszlopban `k1`, és a kimenet: „k0 may be removed from the
   ring: 0 rows in every sealed column”. Amíg ezt nem írja ki, a régi kulcs marad.
8. **A régi kulcs kivétele:** a `.env`-ből a `VENTTASK_TOKEN_KEK` sor (és ha van, a `k0:` bejegyzés)
   törlése, `secrets:kek-status` az `ops` konténerben, `dc up -d --wait`, végül ismét `secrets:kek-status` — kilépési kód 0. Ha nem
   0 („not in the key ring”), tedd vissza a kulcsot, és futtasd újra a 6. lépést.
9. **A régi kulcs megőrzése:** a `k0` offline, a tulajdonos őrzésében marad, amíg az ezzel készült
   adatbázis-mentések le nem járnak (30 nap); régebbi mentés visszaállításához vissza kell tenni a gyűrűbe.

Visszalépés: a 8. lépés előtt bármikor `VENTTASK_TOKEN_KEK_ACTIVE=k0` + újraindítás — a `k1`-re
csomagolt sorok tovább nyílnak, mert a `k1` a gyűrűben marad.

## Közös leírás-szerkesztés bekapcsolása (M7.10–M7.11, ADR-0024)

A `venttask.features.crdt` (`VENTTASK_CRDT`) élesben **ki** marad, amíg a tulajdonos át nem billenti
(HUMAN-QUEUE H76). Kikapcsolva a `/crdt` végpontok 404-et adnak, a `crdt.*` csatornák mindenkit
elutasítanak, a task-panel a klasszikus leírás-szerkesztőt mutatja, és a Yjs-chunk nem töltődik le.

1. **Előfeltétel:** az M7.10–M7.11 migrációi lefutottak (`crdt_subjects`, `crdt_updates`,
   `crdt_snapshots`, `tasks.description_version`); a Reverb és a Horizon `realtime` sora fut; a napi
   `crdt:prune` az ütemezőben (03:54).
2. **Próba stagingen / dev-en:** `VENTTASK_CRDT=true`, `php artisan config:cache`, Horizon újraindítás.
   Két böngésző (két fiók) ugyanazon a taskon: a gépelés ≤ 1 s alatt átér, a presence-sor a másik
   nevét mutatja, a kurzor a színével és nevével látszik; egy `/v1 PATCH` után mindkettőn
   „A leírás máshol módosult” toast; a tag eltávolítása után a kitett félnél „Már nincs hozzáférésed”
   kártya. `npx playwright test tests/e2e/m7-shared-editing.spec.ts` a bekapcsolt környezet ellen.
3. **Bekapcsolás élesben:** a szerver `.env`-jében `VENTTASK_CRDT=true`, majd `php artisan config:cache`
   és `php artisan horizon:terminate` (a worker az új konfigot olvassa). Új deploy nem kell.
4. **Figyelés az első napokban:** `crdt_reconcile_failed`, `crdt_revoke_failed` és a CRDT-végpontok
   429 / 413 arányai a strukturált logban; a `crdt_updates` tábla mérete (`crdt:prune` után csökken).
5. **Visszakapcsolás (kill switch):** `VENTTASK_CRDT=false` + `config:cache` + `horizon:terminate`.
   A panel azonnal a klasszikus szerkesztőre áll; a leírás a legutolsó checkpoint (a kanonikus JSON),
   adat a checkpoint óta gépelt, még nem mentett szövegen túl nem vész el. A CRDT-táblák maradnak,
   a `crdt:prune` takarítja őket.
