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

