# ADR-0019 — KEK-rotáció: kulcsazonosító az envelope-ban, kulcsgyűrű, újracsomagolás

**Státusz:** elfogadva (a tulajdonos, 2026-12-02: „jóváhagyom ahogy gondolod”, kötegelt döntések a HUMAN-QUEUE H74-ben) — korábban: javasolt — a tulajdonos kötegelt jóváhagyására (M7.0); kiegészíti az ADR-0017-et
**Dátum:** 2026-12-02
**Terv:** [M7-terv.md — M7.1](../plans/M7-terv.md) · **Figma:** nincs (üzemi funkció, felülete nincs)

## Kontextus

Az ADR-0017 szerint harmadik fél nagy értékű tokenjei (OAuth refresh token —
`oauth_connections.refresh_token_sealed`, Asana-token — `import_runs.token_sealed`) envelope-
titkosítással, a `VENTTASK_TOKEN_KEK` kulccsal és `@venture/crypto-core`-ral (`CryptoCoreSecretSealer`)
tárolódnak. Az envelope ma `{v:1, dek, ct}` (base64 JSON): a `dek` a KEK alá csomagolt adatkulcs, a
`ct` a titok az adatkulcs alatt, az aad a sorhoz köti (`venttask:oauth:{provider}:{sub}:{id}`,
`venttask:import:{workspace}:{run}`). Az envelope nem mondja meg, melyik KEK csomagolta: a KEK
cseréje ma minden meglévő titkot olvashatatlanná tenne. Az ADR-0017 a rotációt („`kid` az envelope-ban,
újracsomagoló job”) az M7-re tolta. Az M7.7 webhook-titkai (`webhook_endpoints.secret_sealed`, ADR-0021)
már az új formátumba kerülnek, ezért a rotáció előre jön.

## Döntés

- **Envelope v2:** `{v:2, kid, dek, ct}`. A `kid` rövid ASCII azonosító (`^[a-z0-9]{1,16}$`). Ugyanaz a kulcs két kid alatt érvénytelen gyűrű (security review, 2026-12-02). A
  `dek`, a `ct` és az **aad változatlan** jelentésű: a v1 → v2 váltás csak a csomagolásról szól, a
  titok kötése a sorhoz nem változik.
- **Kulcsgyűrű a configban:** `VENTTASK_TOKEN_KEKS` (kid → base64 32 bájtos kulcs) és
  `VENTTASK_TOKEN_KEK_ACTIVE` (kid); `env()` csak a `config/venttask.php`-ban. A régi, egykulcsos
  `VENTTASK_TOKEN_KEK` a **`k0`** kid alá képeződik, így a meglévő v1 envelope-ok `k0`-ként nyílnak.
  Az aktív kid kötelezően szerepel a gyűrűben; ha nem, a sealer `available() = false` (Null-szerű
  viselkedés, „nincs beállítva”), titkot nem csomagol.
- **`seal()`** mindig az aktív kid-del, v2-t ír. **`open()`** a kid szerint választ kulcsot (v1 → `k0`);
  ismeretlen vagy a gyűrűből hiányzó kid → `SealRefused`, a log csak a mező nevét, a sor-azonosítót és
  a kid-et tartalmazhatja, titkot és kulcsot soha.
- **Kontraktus:** a `SecretSealer` `needsRewrap(string $sealed): bool`-lal bővül (v1 vagy nem aktív kid
  → igaz). Az újracsomagolás a sealer belső művelete: a régi kid-del kibontja az adatkulcsot, az aktív
  kid-del újra csomagolja; a **`ct` bájtjai nem változnak**, így az aad-kötés sem. A titok nyílt
  szövege az újracsomagoláshoz nem kell.
- **`SealedColumns` regiszter** (Platform): minden lepecsételt oszlopot felsorol a hozzá tartozó
  aad-építővel — `oauth_connections.refresh_token_sealed`, `import_runs.token_sealed`, később
  `webhook_endpoints.secret_sealed`. Új lepecsételt oszlop csak a regiszterbe vétellel kerülhet be
  (architektúra-teszt).
- **`secrets:rewrap`** (konzolparancs az `ops` konténerben — a Horizon élesben csak az app szerepet ismeri, a parancsnak az owner szerep kell (M7.1 megvalósítás, 2026-12-02); 500-as kötegek, `--dry-run`): a regiszter minden során, ahol
  `needsRewrap()`, újracsomagol, majd **a regiszter aad-jával teljes `open()`-nel ellenőriz**, és csak
  siker után ír. Soronként külön tranzakció, optimista feltétellel (`WHERE <oszlop> = <régi érték>`):
  közben megváltozott sort kihagy, a következő futás felveszi. Hibás sor a régi kid-en marad, és
  számlálódik.
- **`secrets:kek-status`:** lepecsételt oszloponként és kid-enként darabszám (titkot nem ír ki); nem nulla
  kilépési kód, ha van sor a gyűrűben nem szereplő kid-en.
- **A régi KEK kivétele emberi lépés**, és csak akkor, ha a `kek-status` a régi kid-en minden oszlopban
  **0**-t mutat (runbook: `docs/runbooks/deploy.md`, „KEK-rotáció” fejezet: új kulcs → a gyűrűbe → aktívvá tétel → rewrap
  → status = 0 → a régi kid kivétele → deploy).
- **KAT-vektorok kötelezők** (venture-security, kripto-szabály): (1) a meglévő v1 Asana-KAT `k0`-val nyílik;
  (2) rögzített KEK-gyűrűvel, rögzített adatkulccsal és a pinelt crypto-core verzióval készült v2-vektor
  az elvárt nyílt szöveget adja; (3) a v1-vektor újracsomagolva v2/`k1` lesz, `k1`-gyel nyílik, `k0`
  nélkül is; (4) kid-csere az envelope-ban, más sor aad-ja és csonkított `dek` → `SealRefused`. A
  vektorok a `tests/Fixtures`-ben, a `NoRawCryptoTest` zöld marad (saját primitív nincs).

## Következmények

- Séma nem változik: a kid az envelope-ban van.
- A KEK-rotáció állásidő nélkül futtatható, a v1 envelope-ok a rewrap végéig is olvashatók.
- Egy kiszivárgott régi KEK a rewrap és a kulcs kivétele után már nem nyit semmit (a régi
  adatbázis-mentések kivételével — ezek a 30 napos mentési ablakig a régi KEK-kel nyílnak; a runbook
  ezt rögzíti: a régi kulcsot a mentések lejártáig offline, emberi őrzésben kell tartani).
- Az APP_KEY-es titkokra (ADR-0017) ez az ADR nem vonatkozik; azok rotációja marad az
  `APP_PREVIOUS_KEYS`.
- HUMAN-QUEUE: az éles rotáció (kulcsgenerálás, aktiválás, a régi kivétele) emberi lépés.

## Elvetett alternatívák

- **Teljes újratitkosítás (open + seal új adatkulccsal):** a nyílt titkot memóriába hozná, és nem ad
  több védelmet, mint az adatkulcs újracsomagolása.
- **Kid az aad-ban:** a kid cseréje így is elbukik (a rossz KEK nem bontja ki az adatkulcsot), az aad
  módosítása viszont minden meglévő v1 titkot újrapecsételést igényelne.
- **Kulcs-azonosítás próbálgatással (minden KEK-kel megpróbálni):** lassú, és nem mondja meg, mikor
  vehető ki egy régi kulcs.
- **Külső KMS (`@venture/kms`):** a család KMS-e még nem él a ventTask környezetében; ha elérhető lesz, a
  kulcsgyűrű forrása a sealer mögött cserélhető, az envelope v2 marad.
