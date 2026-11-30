# ADR-0016 — AI-asszisztens: csak tervet ad, ember hagyja jóvá

**Státusz:** elfogadva (Tamás, 2026-11-29) — felváltja az ADR-0011-et az M6.9 asszisztens erejéig
**Dátum:** 2026-11-29

## Kontextus

Az ADR-0011 szerint a v1-ben nincs AI-hívás, és v1.1-ben a közös Claude-rétegen, külön ADR-rel
érkezhet. A tulajdonos 2026-11-29-i döntése (M6 brief) behúzza a Claude AI-asszisztenst az M6.9-be: a
felhasználó promptból projektet, szekciót és taskot hozhat létre vagy módosíthat. Ez felülírja a
CLAUDE.md korábbi „AI-hívást bekötni (v1-ben nincs)” sorát. A kockázat: a modell a felhasználó nevében
írna, a workspace tartalma (amit más ember írt) pedig prompt-injectiont hordozhat.

## Döntés

- **Kontraktus:** `ClaudeAssistant` interfész Null driverrel; az élő driver a közös Venture AI-rétegen
  át hív (Claude API; a modell és a kulcs config-ból). `CLAUDE_LIVE` flag — átbillentése emberi lépés
  (HUMAN-QUEUE).
- **Csak szerveroldalon.** A kliens soha nem hív modellt, és kulcsot sem lát.
- **Csak strukturált terv, tool use-zal.** A tool-allowlist: `create_project`, `create_section`,
  `create_task`, `update_task`, `move_task`, `assign`, `set_dates`, `add_subtasks`, `apply_template`.
  A szerver minden tool-argumentumot sémára validál; szabad szöveges írás nincs, ismeretlen tool vagy
  érvénytelen argumentum elutasított.
- **Előnézet, majd alkalmazás.** A terv checklistként (létrehozás) vagy előtte → utána táblaként
  (módosítás) jelenik meg; semmi nem mentődik, amíg a felhasználó az „Alkalmaz”-ra nem kattint. Az
  alkalmazás egyetlen tranzakció a **meglévő Actionökön** át (ugyanaz a policy, RLS, If-Match, audit);
  egy UndoToken a teljes tervre (60 s); taskonként egy aktivitás-sor „ventTask AI, X nevében”.
  Legfeljebb 50 változás tervenként; bármely hibánál az egész terv visszagördül, hibatoasttal. Ismeretlen
  ember vagy projekt: a sor jelöli, a modell nem talál ki semmit.
- **Bekapcsolás:** workspace-szinten owner / admin kapcsolja (alapból ki), havi kérés-kerettel; rate
  limit felhasználónként és workspace-enként.
- **Kontextus-minimalizálás.** Elmegy: a felhasználó által látható projektek, szekciók és tagok neve és
  azonosítója; a mai dátum, időzóna, nyelv; konkrét task tartalma, ha a prompt hivatkozik rá és a
  felhasználó látja. Soha nem megy el: más workspace adata, a felhasználó által nem látott privát task,
  titok, e-mail-cím.
- **Prompt-injection:** a workspace tartalma adat, nem utasítás; a védelem a tool-allowlist, az
  argumentum-validálás és a kötelező emberi jóváhagyás együtt.
- **Log tartalom nélkül:** csak azonosítók, tokenszám, tool-nevek (a személyes adat sima szövegként
  logba tilos szabály alapján).
- **Hatókör:** AI-hívás kizárólag ebben az asszisztensben van; máshol (gyors felvétel értelmezője, egyéb
  funkció) nincs. A modell eredménye előnézet és jóváhagyás nélkül sehová nem mentődik.

## Következmények

- A CLAUDE.md „Soha ne” sora: AI-hívás az M6.9 asszisztensen kívül nincs (ez az ADR).
- HUMAN-QUEUE: Claude API-kulcs, modell és havi költségkeret a közös AI-rétegen; ÁSZF / DPA AI-
  feldolgozási kiegészítés. Ha a közös réteg nem érhető el: a Null driverrel készül el a csomag.
- Az AI-írások auditja ugyanaz, mint az emberi íróké, a szerző a kérő felhasználó; az aktivitás-sor
  jelöli az AI-eredetet.
- Új tesztek: Fake asszisztens rögzített tervekkel; láthatóság-szivárgás (nem szerkeszthető task kimarad,
  nem látható task neve nem szivárog); visszavonás, keret-túllépés, kikapcsolt workspace, öt nyelv.
- Az ADR-0011 az M6.9-en kívüli AI-ra továbbra is érvényes (egyéb AI: M7 backlog, külön döntés).

## Eltérés / módosítás (2026-11-30)

- **Közös Venture AI-réteg nincs.** Sem a `venture-sdk`-ban, sem más Venture-repóban nem létezik olyan
  réteg, amelyen át az élő driver hívhatna; a Döntés „a közös Venture AI-rétegen át hív” sora így nem
  teljesíthető.
- **Helyette átmeneti, közvetlen driver.** Az élő driver (`AnthropicClaudeAssistant`) közvetlenül az
  Anthropic Messages API-t hívja (Laravel HTTP-kliens), kizárólag a `ClaudeAssistant` kontraktus
  mögött; a kulcs és a modell config-ból (env), a hívás teljes határideje 90 s. Ha a közös réteg
  megszületik, a driver a kontraktus mögött kicserélhető — a hívó kód, a tesztek és a Null / Fake
  driver nem változik.
- **`CLAUDE_LIVE` csak a tulajdonos kifejezett elfogadása után billenthető.** Mielőtt a flag `true`
  lesz, a tulajdonosnak írásban (a HUMAN-QUEUE H44 első lépéseként, dátummal) el kell fogadnia, hogy a
  közös réteg helyett ez az átmeneti, közvetlen driver hív élesben. Elfogadás nélkül a flag `false`
  marad, és az asszisztens a Null driverrel „nincs beállítva” állapotot mutat.
