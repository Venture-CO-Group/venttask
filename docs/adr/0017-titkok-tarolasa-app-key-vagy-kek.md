# ADR-0017 — Titkok tárolása: APP_KEY vagy KEK

**Státusz:** elfogadva (M6 záró review, venture-security ajánlása, 2026-11-30)
**Dátum:** 2026-11-30

## Kontextus

Az M6-ban több új, a ventTask által kiadott vagy őrzött titok jelent meg: az űrlap-link tokenje
(M6.6 E3), a naptár-feed és az e-mailből-task cím tokenje (M6.8 I1 / I2), a böngésző-push
feliratkozás végpontja és kulcsai (M6.7 E5), valamint harmadik fél hosszú életű tokenjei (Google
Drive refresh token, M6.8 G1; Asana-token, ADR-0010). A HUMAN-QUEUE H58 (3), H59 (2), H60 (1) és H61
(3) azt kérdezte, melyikhez elég a Laravel `APP_KEY`-alapú titkosítás, és melyikhez kell a
`VENTTASK_TOKEN_KEK` + `@venture/crypto-core` envelope.

## Döntés

- **APP_KEY elfogadott** azokhoz a titkokhoz, amelyeket a ventTask maga ad ki, csak a ventTaskon
  belül érnek valamit, és bármikor újragenerálhatók: űrlap-token, ICS-feed token, inbound e-mail
  cím tokenje, push-feliratkozás (végpont + böngésző-kulcsok). Keresés mindig SHA-256 hash-sel, a
  titkosított másolat csak az újramutatáshoz kell.
- **KEK kötelező** harmadik fél nagy értékű tokenjeihez (OAuth refresh token, Asana-token és minden
  jövőbeli külső szolgáltatás hosszú életű hitelesítője): envelope-titkosítás `crypto-core`-ral,
  `VENTTASK_TOKEN_KEK`, aad = szolgáltató + sub + sor-azonosító (`SecretSealer`).
- **APP_KEY-rotáció:** `APP_PREVIOUS_KEYS`-szel (deploy/README.md); a régi kulccsal titkosított
  másolatok olvashatók maradnak, újraírás nem kell.
- **KEK-rotáció** (kulcsazonosító, `kid` az envelope-ban, újracsomagoló job): M7 backlog.

## Következmények

- Ha egy APP_KEY-es titok kiszivárog, a kár a ventTaskra korlátozódik, és a felhasználó
  újragenerálhatja; a KEK-es titok szivárgása külső fiókot érintene, ezért kapja az erősebb védelmet.
- Új titok bevezetésekor ez az ADR dönti el a szintet; kétes esetben KEK.
