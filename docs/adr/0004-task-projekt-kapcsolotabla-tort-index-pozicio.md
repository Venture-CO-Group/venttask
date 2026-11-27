# ADR-0004 — Task ↔ projekt kapcsolótábla, tört indexű pozíció

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Az Asana-import veszteségmentességéhez egy tasknak több projektben is lennie kell, projektenként saját szekcióval és sorrenddel.

## Döntés

`project_tasks` (task_id, project_id, section_id, position). A `position` tört indexű szöveges kulcs; áthelyezés egyetlen sort ír. A `tasks` táblán nincs `section_id`.

## Következmények

Időnkénti újrasúlyozás háttérjobbal.

## Megvalósítás — újrakulcsolás (M3.8)

A tört indexű kulcs ugyanarra a helyre ismételt beszúrásnál nő. A `positions:rekey` (hetente,
kézzel is futtatható) a `config/venttask.php` `position_lists` listáin megy végig, és csak azokat a
listákat számozza újra (`FractionalIndex::nth`), amelyekben a leghosszabb kulcs 200 karakternél
hosszabb. A sorrend változatlan (egyezésnél az `id` dönt, ahogy az olvasók is rendeznek). Listánként
egy tranzakció, ugyanazzal az advisory lockkal, amit a lista írói vesznek — a közben érkező
áthelyezés megvárja, és az újraszámozott listába kerül. Az érintett projektek `ProjectChanged`
(`rekeyed`) eseményt kapnak: a nyitott boardok újraolvassák magukat.

