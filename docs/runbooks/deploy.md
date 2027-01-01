# Telepítés (Products box)

Az M5-ben készül el. Irány: GitHub Actions → GHCR image → Products box, Docker Compose, Caddy
TLS a `task.ventureco.app`-ra, saját PostgreSQL-adatbázis és szerepek, napi dump Wasabi EU
Object Lock bucketbe, heti visszaállítás-teszt.

## Lépések telepítéskor (eddig ismert)

- `php artisan migrate --database=pgsql_owner --force`
- `php artisan search:reindex` — Meilisearch-indexek és beállításaik (idempotens; ADR-0014).
  Éles env: `SCOUT_DRIVER=meilisearch`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY` (master/admin kulcs,
  csak szerveren), `SEARCH_INDEX_PREFIX=production_`.
- **M7.8 automatizációk (ADR-0022):** új Horizon-supervisor az `automations` sorra
  (`config/horizon.php`, élesben 2 folyamat) — a deploy után `php artisan horizon:terminate`, hogy a
  supervisor induljon. Két új ütemezett parancs (a `schedule:run` futtatja, külön teendő nincs):
  `automations:due` 15 percenként (a „Közeleg a határidő” szabályok és az elveszett futások újra
  sorba vétele) és `automations:prune` naponta 03:56-kor (a 30 napnál régebbi futássorok).
  Ellenőrzés a deploy után: a Horizon-felületen látszik az `automations` supervisor, és egy próba-szabály
  (projekt → Automatizációk) futása megjelenik a futásnaplóban.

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
(HUMAN-QUEUE H81). Kikapcsolva a `/crdt` végpontok 404-et adnak, a `crdt.*` csatornák mindenkit
elutasítanak, a task-panel a klasszikus leírás-szerkesztőt mutatja, és a Yjs-chunk nem töltődik le.

1. **Előfeltétel:** az M7.10–M7.11 migrációi lefutottak (`crdt_subjects`, `crdt_updates`,
   `crdt_snapshots`, `tasks.description_version`); a Reverb és a Horizon `realtime` sora fut; a napi
   `crdt:prune` az ütemezőben (03:54).
2. **Próba stagingen / dev-en:** `VENTTASK_CRDT=true`, `php artisan config:cache`, Horizon újraindítás.
   Két böngésző (két fiók) ugyanazon a taskon: a gépelés ≤ 1 s alatt átér, a presence-sor a másik
   nevét mutatja, a kurzor a színével és nevével látszik; egy `/v1 PATCH` után mindkettőn
   „A leírás máshol módosult” toast; a tag eltávolítása után a kitett félnél „Már nincs hozzáférésed”
   kártya. `npx playwright test tests/e2e/m7-shared-editing.spec.ts` a bekapcsolt környezet ellen.
3. **Bekapcsolás élesben:** a szerver `.env`-jében `VENTTASK_CRDT=true`, majd a `/srv/apps/venttask` alatt
   a konténerek újralétrehozása: `VENTTASK_TAG=$(cat .deployed-tag) docker compose -p venttask -f compose.prod.yml up -d --wait app horizon`.
   A `.env` csak ekkor kerül be, a `config:cache` és a `horizon:terminate` nem elég. Új kiadás nem kell.
4. **Figyelés az első napokban:** `crdt_reconcile_failed`, `crdt_revoke_failed` és a CRDT-végpontok
   429 / 413 arányai a strukturált logban; a `crdt_updates` tábla mérete (`crdt:prune` után csökken).
5. **Visszakapcsolás (kill switch):** `VENTTASK_CRDT=false`, majd a 3. pont parancsa.
   A panel azonnal a klasszikus szerkesztőre áll; a leírás a legutolsó checkpoint (a kanonikus JSON),
   adat a checkpoint óta gépelt, még nem mentett szövegen túl nem vész el. A CRDT-táblák maradnak,
   a `crdt:prune` takarítja őket.

## Első kiadás az M8.1 importtal

A kiadást üres `import` sornál indítsd (nincs futó vagy várakozó import). A régi kód által sorba tett beolvasások 3 próbát
kaptak, és az új, workspace-enkénti várakozás ebbe beleszámít, ezért hibásan „nem érhető el” állapotba kerülhetnének.
Az érintett forrást törölni és újra kiválasztani elég, adat nem vész el.

## Kimenő webhookok — egress és tűzfal (M7.7, ADR-0021)

A webhookot **kizárólag** a dedikált `webhooks` konténer küldi (`deploy/compose.prod.yml`; `HORIZON_ROLE=webhooks`
→ csak a `webhooks` Horizon supervisor, élesben 2 folyamat). A `horizon` konténer nem futtatja ezt a supervisort
(a `config/horizon.php` fail-closed: `HORIZON_ROLE` nélkül a `webhooks` supervisor sehol nem indul el a fő
konténerben). A `webhooks` konténer saját hálón van (`venttask-webhooks`, `172.31.21.0/24`, IPv6 nélkül; a konténer
`172.31.21.10`, a Redis ezen a hálón `172.31.21.20`), a Postgres felé a `products-db` hálón a `172.31.1.250` címről
éri el az adatbázist. **Nincs a `venttask_default` hálón**: onnan az app, a reverb és a meilisearch szűretlenül
elérhető lenne egy 172.20.x forráscímről, amit a szabály nem fed.
**A `WEBHOOKS_LIVE=true` élesben már be van állítva (a tulajdonos döntése, 2026-12-02): a kód a deploy
pillanatában élesedik, ezért a tűzfal-lépés a deploy ELŐTT kell.**

Az alkalmazás saját védelme (`App\Modules\Api\Infrastructure\SafeHttpClient`, mentéskor és minden
kísérletnél): csak `https`, 443 / 8443, IP-literál, nem-ASCII és helyi név tiltva; DNS után **minden**
A / AAAA nyilvános (loopback, RFC 1918, link-local + 169.254.169.254, CGNAT, 0/8, multicast, fenntartott;
IPv6 csak 2000::/3); a kapcsolat az ellenőrzött IP-re pinnelve (`CURLOPT_RESOLVE` + `CURLOPT_CONNECT_TO`,
`CURLINFO_PRIMARY_IP` ellenőrzés), átirányítás és proxy nincs, 5 s, 64 KB olvasás. A tűzfal a második
védvonal, ha az alkalmazás-szintű ellenőrzés valaha hibázna.

1. **Host-tűzfal a webhook-konténer kimenő forgalmára** (a szabály a venture-infra repóban él:
   `boxes/products/scripts/docker-user-rules.sh`, `venture-docker-user.service`; a `box.env`-ben
   `EGRESS_RESTRICTED_SOURCES` + `EGRESS_ALLOW` — a címeket a compose-fájllal együtt kell változtatni).
   A `DOCKER-USER` lánc `VENTURE-EGRESS` alláncába a `172.31.21.10` és a `172.31.1.250` forráscímre:
   ```
   -m conntrack --ctstate RELATED,ESTABLISHED                      -j RETURN
   -s 172.31.21.10/32 -d 172.31.21.20/32 -p tcp --dport 6379       -j RETURN   # Redis
   -s 172.31.1.250/32 -d 172.31.1.0/24   -p tcp --dport 5432       -j RETURN   # Postgres
   -s <forrás> -d 0.0.0.0/8 | 10.0.0.0/8 | 100.64.0.0/10 | 127.0.0.0/8 | 169.254.0.0/16
               | 172.16.0.0/12 | 192.168.0.0/16 | 224.0.0.0/4 | 240.0.0.0/4  -j DROP
   -j RETURN                                                        # a nyilvános internet
   ```
   plusz `INPUT -s <forrás> -m conntrack --ctstate NEW -j DROP` (a host saját szolgáltatásai, a Docker-gateway
   `172.31.21.1` sem elérhető). A Docker beágyazott DNS-e (127.0.0.11) a konténer névterében van, nem érinti a
   tűzfalat. **Rossz forráscím esetén** (a compose és a `box.env` eltér): a szabály nem illeszkedik, a konténer
   védetlenül küld (csendes hiba) — ezért az ellenőrzés (4. pont) a tűzfal élesítésének része.
   **Sorrend élesben:** (a) venture-infra PR merge + a boxon `git pull` + `sudo systemctl restart
   venture-docker-user.service` (a szabályok a még nem létező címekre is ártalmatlanok); (b) `iptables -S
   VENTURE-EGRESS` ellenőrzés; (c) csak ezután a ventTask deploy (`deploy.sh sha-…`), ami létrehozza a hálót
   és elindítja a `webhooks` konténert. Az első deploy a `redis` konténert újra létrehozza (új hálót kap): pár
   másodperc Redis-kiesés, a `--save 60 100` a leállításkor ment.
2. **DNS:** a szerver resolvere ne split-horizon belső resolver legyen (ha az, a belső zónák privát
   címre oldódnak — ezt a kód tiltja, de legyen dokumentálva).
3. **Deploy után:** a `deploy.sh` a `webhooks` szolgáltatást is felhozza (`docker compose -p venttask ps webhooks`
   → running; `docker compose -p venttask logs --tail 20 webhooks`), majd `php artisan webhooks:dispatch` kézzel
   egyszer — a kimenet „N queued”, nem „egress off”. (A `horizon:terminate` minden Horizon-mastert leállít,
   mindkét konténert; a `restart: unless-stopped` újraindítja őket.)
4. **Ellenőrzés:** Beállítások · Webhookok → egy teszt-endpoint (pl. egy saját `https://` fogadó) →
   „Teszt-ping küldése” → „Ping elküldve — nézd a kézbesítési naplót”; néhány másodperc múlva a naplóban a `ping`
   sor 200-zal (vagy a hibakóddal). A teszt-ping is a `webhooks` sorra kerül (`ManageWebhookEndpoints::ping` →
   `SendWebhookDelivery`), tehát **csak a `webhooks` konténerből** megy ki, a host-tűzfal mögül — az `app`
   konténer semmilyen webhook-kérést nem küld. Ha a ping „Sorban” marad, a `webhooks` konténer nem fut, vagy a
   `WEBHOOKS_LIVE` ki van kapcsolva.
   Tűzfal-ellenőrzés a `webhooks` konténerből (a kimenetnek időtúllépés / `Network unreachable`, nem válasz kell):
   `docker compose -p venttask exec webhooks php -r 'foreach (["172.20.0.1","169.254.169.254","10.0.0.1"] as $h) { $s=@fsockopen($h,80,$e,$m,3); echo $h," ",$s?"OPEN (HIBA)":"dropped",PHP_EOL; }'`
   és egy nyilvános cél: `… exec webhooks php -r 'echo @fsockopen("1.1.1.1",443,$e,$m,3)?"ok":"FAIL",PHP_EOL;'`. Egy `https://169.254.169.254/` vagy belső nevű URL
   mentése 422-t ad.
5. **Ütemezés:** `webhooks:dispatch` percenként, `webhooks:prune` 03:55-kor (`routes/console.php`).

Visszalépés: `WEBHOOKS_LIVE=false` + `docker compose -p venttask up -d webhooks horizon app` — semmi nem megy ki, a kézbesítések a sorban várnak
(kísérlet nem számít, semmi nem kapcsol ki), a teszt-ping is „Sorban” marad a naplóban.

Az egress-szétválasztás visszavonása (a webhookok közben `WEBHOOKS_LIVE=false`-on): a ventTask előző címkéjének
deployja (`deploy.sh $(cat .previous-tag)`) a `webhooks` konténert `--remove-orphans`-szal eltávolítja, a
`horizon` a régi konfigurációval újra futtatja a `webhooks` supervisort; a `venttask-webhooks` háló
`docker network rm venttask-webhooks` (csak ha már nincs tagja). A tűzfal-szabályok a venture-infra
visszaállított `box.env`-jével és `systemctl restart venture-docker-user.service`-szel vonhatók vissza.
