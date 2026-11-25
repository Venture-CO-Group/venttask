# ADR-0006 — FileStorage interfész, Wasabi EU

**Státusz:** elfogadva (Tamás, 2026-11-25)
**Dátum:** 2026-11-25

## Kontextus

A fájltárolás gazdája a ventVault; a ventTask v1-hez Wasabi S3 kell.

## Döntés

`FileStorage` interfész; v1-ben `WasabiS3Storage`, tesztben `FakeStorage`, dev-ben MinIO. Később `VentVaultStorage`, adatmigráció nélkül.

## Következmények

Időben korlátos kivétel az „egy képesség — egy gazda" alól.
