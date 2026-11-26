# ADR-0012 — Valós idő és ütközéskezelés

**Státusz:** javasolt
**Dátum:** 2026-11-25

## Kontextus

Több kliens egyszerre szerkeszt.

## Döntés

Reverb privát csatornák; mezőszintű utolsó-írás-nyer verziószámmal (`If-Match`, ütközés 409); a leírás zárolás-jelzéses; CRDT nincs a v1-ben.

## Következmények

A felület információs toasttal jelzi mások változását.

## Megvalósítás (M1.5)

- **Csatornák:** `project.{workspaceId}.{projectId}` (privát és jelenlét) és `user.{sub}` (Saját napom,
  hozzárendelés). Belépés: a tagságot a szerver számolja (`Tenancy\AsMember`), utána a projekt saját
  láthatósága (ADR-0003) abban a workspace-scope-ban. Jelenlétben csak `sub` és név megy ki.
- **Vékony üzenet:** `{type, id, change, actor, workspace_id}` — a tartalom soha. A kliens az API-n át
  olvassa újra az erőforrást, így minden láthatósági szabály ott érvényesül (privát task címe nem
  utazik csatornán). A változtató fül nem kapja vissza a saját változását (`X-Socket-ID`, `toOthers`).
- **≤ 1 s:** a domain eventet az outbox commit után azonnal jelzi (`OutboxRecorded`, nem tartós); a
  broadcast saját sorban megy (`redis-realtime`, blokkoló olvasás, `sleep 0`). Mért: 0,3–0,85 s.
  A tartós fogyasztók (keresés, értesítés) maradnak az outboxon.
- **Újracsatlakozás:** minden (újra)feliratkozás után a nézet csendben újraolvas — ami a kiesés alatt
  történt, nem vész el.
- **Ütközés:** mások változása a nyitott panelen információs toast („Anna módosította a határidőt”);
  a gépelés alatti címet nem írja felül.
- **Offline sor** (Figma `121:9510`): a jelölt írások (mezőszerkesztés, mozgatás, új task, Saját nap)
  az eszközön várnak, egy task több szerkesztése egy írássá olvad; visszatéréskor sorrendben mennek.
  409-nél a másik fél mezői maradnak, az enyémek az új verzióra kerülnek; végleg elutasított írás
  nevesített hibatoastot kap. A várakozó mezők minden újraolvasás fölött megmaradnak.
- **Böngésző → Reverb** ugyanazon az originen (csak `/app` → Reverb a Caddyben; a `/apps` szerver-API kívülről nem érhető el, a Laravel a belső hálón hívja); az
  `allowed_origins` az `APP_URL` hostja, a kliens-eventek csak tagoktól, rate limittel.
- **Jog elvesztése (TODO M3.1):** akit eltávolítanak a workspace-ből vagy egy privát projektből, a már
  megnyitott csatornán a socket bontásáig kaphat még azonosítókat. M3.1 (tag eltávolítása) teendője:
  `revoked` üzenet a `user.{sub}` csatornára, amire a kliens kilép, és a Reverb-kapcsolat bontása.
- **Offline sor személyenként:** csak a felvevő munkamenete küldheti el; kijelentkezéskor törlődik
  (kliens + `Clear-Site-Data: "storage"`).
