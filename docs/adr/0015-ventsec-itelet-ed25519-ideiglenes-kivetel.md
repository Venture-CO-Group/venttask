# ADR-0015 — A ventSec-ítélet Ed25519-ellenőrzése: ideiglenes kivétel a crypto-core szabály alól

**Státusz:** felváltva (2026-11-29) — a crypto-core v0.2.1 PHP-kötése adja az `ed25519Verify`-t; a ventTask `Signatures` (Platform) azon át ellenőriz, nyers libsodium-hívás nincs (`tests/Architecture/NoRawCryptoTest.php`)
**Dátum:** 2026-11-28 (M5.6 biztonsági kör, B2)

## Kontextus

A platformszabály szerint kripto primitív csak a `@venture/crypto-core`-ból jöhet. A ventSec
scan-ítéletének aláírását (`app/Modules/Files/Infrastructure/VentSec/VerdictVerifier.php`) ma a PHP
beépített libsodium-hívása (`sodium_crypto_sign_verify_detached`) ellenőrzi, mert a crypto-core
PHP-kötése (`bindings/php/VentureCrypto.php`) még nem ad `ed25519Verify`-t — a Rust mag igen.
A ventTask repóból a crypto-core nem szerkeszthető.

## Döntés

Átmenetileg a libsodium-hívás marad, szigorú feltételekkel: csak ellenőrzés (aláírás soha), a
ventSec rögzített nyilvános kulcsával, a ventSec saját KAT-vektoraival tesztelve
(`tests/Unit/Files/VerdictVerifierTest.php`), és amíg a `VENTSEC_SCAN_LIVE` hamis, az ítélet nem is
érkezik élesből. Amint a crypto-core PHP-kötése kiadja az `ed25519Verify`-t, a hívás arra cserélődik
(ugyanazokkal a KAT-vektorokkal), és ez az ADR „felváltva” státuszt kap.

## Következmények

- A crypto-core repóban: `ed25519Verify` a PHP FFI-kötésbe (a Rust oldali strict ellenőrzés már
  létezik) — H31.
- A `VENTSEC_SCAN_LIVE` élesítése előtt a csere megtörténik, vagy a tulajdonos ezt az ADR-t
  elfogadja.
