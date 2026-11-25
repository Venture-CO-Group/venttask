# ADR-0013 — Entitlement: fails open, soha nem töröl

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

A ventPay az entitlementek egyetlen forrása.

## Döntés

A ventPay elérhetetlensége esetén az utolsó ismert entitlement 72 óráig érvényes. Túllépésnél a kereten felüli projektek csak olvashatók lesznek; törlés és kizárás soha.

## Következmények

A `VENTPAY_LIVE` flaget csak ember billenti át.
