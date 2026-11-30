# ADR-0018 — Opcionális If-Match a címke- és mezőírásnál (/v1)

**Státusz:** Elfogadva — a tulajdonos jóváhagyta 2026-11-30 (HUMAN-QUEUE H63; az M6 záró review javaslata) — kiegészíti az ADR-0012-t
**Dátum:** 2026-11-30

## Kontextus

A 7. szabály szerint a task módosítása If-Match verzióval megy, ütközésnél 409 az aktuális
állapottal. Az M6.3-ban a címke- és egyedimező-írás (`PUT /api/v1/w/{ws}/tasks/{id}/labels`,
`PUT /api/v1/w/{ws}/tasks/{id}/fields/{field}`) If-Match-et kapott, és lépteti a task verzióját
(HUMAN-QUEUE H53 (8)). Ezek a végpontok az M6 előtt If-Match nélkül is működtek; a `/v1` szerződést
bővíteni szabad, változtatni nem.

## Döntés

- A két végponton az If-Match **opcionális** marad a külső `/v1`-hívóknak: ha a fejléc jön és
  elavult, 409 a task aktuális állapotával; ha nem jön, az írás az utolsó-író-nyer szabállyal megy át.
- A ventTask saját kliense **mindig** küldi a fejlécet (sávhúzás, task-panel), így az app felületén
  az ütközés mindig kiderül.
- Minden más task-mutációnál az If-Match továbbra is kötelező (428 nélküle).

## Következmények

- Visszafelé kompatibilis: a meglévő integrációk nem törnek el.
- Egy jövőbeli `/v2` ezeken a végpontokon is kötelezővé teheti.
