# Design

**Figma:** „Venture Apps — Unified UI v2" → `26 · ventTask`
<https://www.figma.com/design/71xORCWJErMdPRuKEqCznp/?node-id=103-413>

Vizuális kérdésben a Figma dönt. A tokenek a `@venture/design`-ból jönnek, saját token tilos.
App-szín: `app/task` = `#FFE14D` (a Figma `Venture · Color` gyűjteményében már szerepel; a
`venture-design` repóba az M0.5 PR viszi be).

Közös, a ventTask miatt bővített komponensek a Figma `02 · Components` oldalán: `Toast`
(`104:490`), `AppIcon app=task` (`103:407`), `GlowLine app=task` (`103:412`).
App-szintű komponensek a `26 · ventTask` oldalon: `TaskRow` (`106:195`), `TaskCard` (`106:232`).

## 3. Figma node-térkép

### 01 · Core
| Képernyő | Node | Megjegyzés |
|---|---|---|
| My Day | `112:736` | gyors felvétel gépelés közben, értelmezett chipekkel |
| Workspace switcher | `112:1176` | 4 tagság, függő meghívó, létrehozás / csatlakozás / kilépés |
| My Day · Empty | `112:1686` | üres állapot + billentyű-tippek |
| Quick add (Q) | `112:1916` | modális felvétel, mezőchipek, „Create more" |
| Command palette (⌘K) | `112:2417` | „This workspace / All workspaces" kapcsoló |
| Inbox | `112:2959` | átívelő, előnézeti panellel |

### 02 · Project views
| Képernyő | Node |
|---|---|
| Project · List | `113:1488` |
| List · Filter & bulk select | `113:2009` |
| Project · Board | `113:2662` |
| Board · Dragging & column menu (WIP, drop slot) | `113:3350` |
| Calendar · Month | `113:4120` |
| Calendar · Week & unscheduled | `113:4567` |

### 03 · Task
| Képernyő | Node |
|---|---|
| Task detail (drawer) | `114:3248` |
| Task detail · Comments, activity & mention | `114:4199` |
| Task pickers & menus (felelős, dátum, ismétlődés, prioritás, címke, projekt, függőség, ⋯ menü, egyedi mező, rendezés) | `114:5098` |
| Attachments & upload states | `115:4229` |
| New project (sablonok) | `115:4372` |
| Project · Empty (tanító taskok) | `115:5199` |

### 04 · Project settings, archive, trash, labels
| Képernyő | Node |
|---|---|
| Project settings · General | `115:5565` |
| Project settings · Members | `115:5864` |
| Project settings · Fields & sections | `115:6271` |
| Project · Archived (read-only) | `116:5388` |
| Settings · Trash | `116:5931` |
| Settings · Labels | `116:6362` |

### 05 · Workspace
| Képernyő | Node |
|---|---|
| Settings · Members (+ tag-menü) | `116:6744` |
| Settings · Invite people | `116:7267` |
| Settings · Invitations & invite link | `116:7630` |
| Settings · Roles & permissions | `116:8058` |
| Settings · Remove member | `116:8457` |
| Settings · Workspace general | `116:8766` |

### 06 · Billing és személyes beállítások
| Képernyő | Node |
|---|---|
| Plan & billing | `117:6997` |
| Compare plans | `117:7367` |
| Limits & downgrade (+ ülés-limit) | `117:7887` |
| Profile & language | `117:8360` |
| Notifications | `117:8741` |
| Keyboard shortcuts | `117:9139` |

### 07 · Asana import és export
| Képernyő | Node |
|---|---|
| Import · 1 Source | `118:7908` |
| Import · 2 Detect & preview | `118:8270` |
| Import · 3 Map people & fields | `118:8610` |
| Import · 4 Options | `118:9026` |
| Import · 5 Running | `118:9344` |
| Import · 6 Report (+ undo) | `118:9633` |
| Settings · Import & export (előzmények, export) | `118:9968` |

### 08 · Onboarding és vendég
| Képernyő | Node |
|---|---|
| Sign in with ventSSO (+ átirányítás, hiba) | `119:8795` |
| Accept invitation (+ lejárt meghívó) | `119:8841` |
| 1 Create workspace | `119:8896` |
| 2 Where are you coming from | `119:8971` |
| 3 First project | `119:9044` |
| 4 Invite your team | `119:9133` |
| Guest view (restricted) | `119:9235` |

### 09 · System
| Képernyő | Node |
|---|---|
| Toasts | `120:9280` |
| Motion (élő keyframe-demókkal) | `120:9547` |
| State · Offline & sync | `121:9510` |
| State · Session expired & new version | `121:9984` |
| State · Error & access pages (6 állapot) | `121:10462` |
| State · Loading skeleton | `121:10592` |

### 10 · Localization
| Képernyő | Node |
|---|---|
| HU · My Day | `121:10808` |
| DE · My Day | `121:11227` |
| RU · My Day | `121:11646` |
| ES · My Day | `121:12065` |
| Language menu | `121:12484` |

### 11 · Mobile és e-mail
| Képernyő | Node |
|---|---|
| Mobile · My Day | `122:11405` |
| Mobile · Projects & workspace switcher | `122:11519` |
| Mobile · Board | `122:11659` |
| Mobile · Task detail | `122:11897` |
| Mobile · Quick add sheet | `122:11990` |
| Mobile · Inbox | `122:12114` |
| Email · Workspace invitation | `122:12242` |
| Email · Daily digest | `122:12267` |
| Email · Mention / assignment | `122:12317` |

### 12 · Marketing landing
| Képernyő | Node |
|---|---|
| Landing · Desktop (1440, teljes oldal) | `124:12012` |
| Landing · Mobile (390) | `125:12347` |
| Landing · Nav states (belépési övezet állapotai) | `125:12493` |

---

## M6 — v1.1 (13–19. sor)

Fájl: `71xORCWJErMdPRuKEqCznp` · oldal: `26 · ventTask` · sorok: 13–19.
Megnyitás: `get_design_context` / `get_screenshot` az alábbi node-okkal.

- **Minden frame alatt „Dev notes” blokk van:** számozott tűk a képernyőn és a hozzájuk tartozó viselkedési
  előírás. **Ezek kötelező elfogadási kritériumok**, ugyanúgy, mint a spec.
- Ha a megvalósítás közben egy képernyő vagy állapot hiányzik, a csomag megáll, és HUMAN-QUEUE-tétel lesz
  belőle („Figma hiányzik: …”). Saját UI-t nem találunk ki.
- A világos téma a `Venture · Color` gyűjtemény új, **„Light (proposal)”** módja. **Csak javaslat:** a
  `venture-design`-ba kizárólag a tulajdonos jóváhagyása után kerül.

| Csomag | Képernyő | Node |
|---|---|---|
| M6.0 | Avatar-menü és nyelv (B13) | `129:12433` |
| M6.0 | Jobb klikkes kontextusmenü (B9) | `129:12777` |
| M6.0 | Összecsukott oldalsáv, működő nav, logó-link (B7 B11 B12) | `131:13165` |
| M6.0 | Workspace-váltó a tartalom fölött (B8) | `131:13400` |
| M6.0 | New task → panel (B5) | `131:13615` |
| M6.0 | Task-panel mezőrács, redline (B6) | `132:14260` |
| M6.0 | Szekció- és Sort-menü tipográfia (B2) | `132:14616` |
| M6.0 | Említéslista és link-popover (B3 B4) | `134:15151` |
| M6.0 | Melléklet-állapotok (B10) | `134:15581` |
| M6.0 | Favicon és app-ikonok (B1) | `134:15766` |
| M6.1 | Beállítások · Profil (ventSSO) | `135:15751` |
| M6.1 | Beállítások · Megjelenés | `135:16061` |
| M6.1 | Beállítások · Out of office | `135:16380` |
| M6.1, M6.7 | Beállítások · Értesítések (push, csendes órák, összefoglaló) | `136:16693` |
| M6.1, M6.8 | Beállítások · Integrációk (ICS, e-mailből task, Google) | `136:17085` |
| M6.1 | Oldalsáv · kedvencek, mappák, ikonok, projektmenü | `136:17418` |
| M6.1 | Billentyűparancs-lap (?) | `137:17730` |
| M6.1 | ⌘K · Legutóbb megnyitott | `137:18054` |
| M6.1 | Világos téma (javaslat) | `137:18261` |
| M6.2 | Task-típusok és dátumtartomány a listában | `138:18615` |
| M6.2 | Approval-döntés a panelen | `138:18792` |
| M6.2 | Dátumtartomány- és emlékeztető-választó | `138:19620` |
| M6.2 | Duplikálás és follow-up | `139:19635` |
| M6.2, M6.3 | Borítókép és kártya-megjelenés | `139:19947` |
| M6.2 | Task-hivatkozás (#) | `139:20343` |
| M6.3 | Swimlane-ek | `140:20912` |
| M6.3 | Projekt-státusz és státuszjelentés | `140:21393` |
| M6.3 | Workload | `141:21436` |
| M6.3 | Dashboard | `141:21924` |
| M6.4 | Becslés és időmérés, futó stopper | `142:21718` |
| M6.4 | Fókuszmód + Pomodoro | `142:22586` |
| M6.5 | Sablon-belépési pontok (New task ▾, projektmenü) | `143:22216` |
| M6.5 | Projekt mentése sablonként | `143:22557` |
| M6.5 | Új projekt sablonból | `143:22798` |
| M6.6 | Projekt-üzenetek | `144:23287` |
| M6.6 | Projekt-doksik (wiki) | `144:23628` |
| M6.6 | Űrlap-szerkesztő | `145:23561` |
| M6.6 | Nyilvános űrlap-oldal | `145:24047` |
| M6.6 | Proofing képen | `145:24140` |
| M6.8, M6.9 | Workspace-beállítások · Integrációk (admin) | `146:24278` |
| M6.8 | Google Drive-link a taskhoz | `146:24601` |
| M6.7 | Böngésző-értesítés és heti összefoglaló e-mail | `146:25502` |
| M6.9 | Claude AI · prompt → terv (létrehozás) | `148:24987` |
| M6.9 | Claude AI · változás-előnézet + visszavonás | `148:25288` |

## M7 (21. sor)

Fájl: `71xORCWJErMdPRuKEqCznp` · oldal: `26 · ventTask` · sor: 21. A keretek a meglévő komponensekből
készültek (a tulajdonos döntése, 2026-12-01); a kód ahhoz igazodik, egy változatban. A „Dev notes”
szabálya ugyanaz, mint az M6-nál. A KEK-rotációhoz (M7.1) nincs felület.

| Csomag | Képernyő | Node | ADR |
|---|---|---|---|
| M7.2a | Több felelős (többes felelős-választó, avatar-stack, szűrő) | `182:28544` | ADR-0027 |
| M7.2 | Doksi-bővítések (sablonválasztó, „Mentés sablonként”, kép-csomópont állapotai, csatolmány-chip) | `167:26654` | — |
| M7.3 | Mentett nézetek (ViewBar „Nézetek ▾”, mentés-párbeszéd) | `167:26610` | — |
| M7.4 | Táblázat nézet | `167:26614` | — |
| M7.5 | Timeline (Gantt) | `167:26618` | — |
| M7.6 | API-kulcsok | `167:26622` | ADR-0020 |
| M7.7 | Webhook-endpointok, szerkesztő, kézbesítési napló | `167:26626` | ADR-0021 |
| M7.8 | Automatizációk (szabályszerkesztő, futásnapló) | `167:26630` | ADR-0022 |
| M7.9 | Nyilvános board-link (megosztás-párbeszéd, nyilvános oldal) | `167:26634` | ADR-0023 |
| M7.10–11 | Közös leírás-szerkesztés (kurzorok, presence-sor, reset-toast) | `167:26638` | ADR-0024 |
| M7.12 | AI: altask-bontás és összefoglaló | `167:26642` | ADR-0025 |
| M7.13 | Másolás másik workspace-be | `167:26646` | ADR-0026 |
| M7.14 | Claude-projekt link | `167:26650` | — |
