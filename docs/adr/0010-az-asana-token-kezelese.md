# ADR-0010 — Az Asana-token kezelése

**Státusz:** elfogadva (M4.3, 2026-11-28)
**Dátum:** 2026-11-25

## Kontextus

Az API-migrátorhoz személyes hozzáférési token kell.

## Döntés

A token csak a futás idejére, envelope-titkosítva (`@venture/kms`) tárolódik, a futás végén (siker és hiba ágon) törlődik; logban, kivételben, Inertia propban nem jelenik meg.

## Következmények

venture-security 2. reviewer kötelező.

## Pontosítás (M4.3)

- A titkosítás a `@venture/crypto-core` PHP-FFI kötésével történik (a `@venture/kms` JS-csomag,
  PHP-oldalon nincs): tokenenként friss, 32 bájtos adatkulcs, ezt a környezetből jövő kulcstitkosító
  kulcs (`VENTTASK_TOKEN_KEK`) csomagolja; a tokent az adatkulcs zárja XChaCha20-Poly1305-tel, a
  futás azonosítója mint társított adat (`venttask:import:{workspace}:{run}`). A boríték verziózott (`v: 1`).
- A token törlődik: a futás végén (siker, hiba, megszakítás), a feladott job után, a vázlat
  elvetésekor, és óránkénti takarítással minden egy napja érintetlen vázlatból.
- Ha nincs könyvtár vagy kulcs, a tokenes út nem jelenik meg — nincs „ideiglenes” saját titkosítás.
- KEK-csere: a borítékban nincs kulcsazonosító, ezért a csere pillanatában futó tokenek nem nyílnak
  meg; a felhasználó újra csatlakozik. Rövid életű adatnál ez elfogadható.
- `zend.exception_ignore_args = On`: hiba esetén sem kerül kulcs vagy token a stack trace-be.

