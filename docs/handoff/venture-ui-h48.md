# Handoff → venture-ui: H48 (VtTooltip, submenu, teleported VtPopover, menu z-index)

Owner decision 2026-12-01 (ventTask HUMAN-QUEUE H48): a separate venture-ui PR. It must be done from a
Claude Code session opened in `venture-ui` — the ventTask write guard blocks editing shared packages
from this repo.

## Repo facts
- Default branch `master`; current version 2.4.0 → this release **2.5.0**. An empty branch
  `feat/h48-tooltip-submenu-popover` already exists locally (from `origin/master`).
- Release pattern: one commit `feat: ui X.Y.0 — …` bumping `package.json`, a `## X.Y.0 — date` entry at
  the top of CHANGELOG.md, README tables updated; merged by PR. Publishing: push tag `v2.5.0` on master
  → `.github/workflows/publish.yml` checks tag = version, builds, tests, `npm publish` (GitHub Packages).
- Tests: Vitest next to components (`src/components/*.test.ts`); harness `harness/fixtures/*Fixture.vue`
  (`:6107/?fixture=name`) + Playwright specs in `e2e/` (Chromium, Firefox, WebKit);
  `src/token-contract.test.ts` fails on any undefined `--vt-*`.
- z tokens (design 2.4.0): dropdown 1000 < sticky 1100 < overlay 1200 < modal 1300 < toast 1400. No
  tooltip/popover token — use overlay and flag the gap to venture-design (no raw values).

## 1. Menu z-index (smallest, do first)
`src/components/VtDropdown.vue` panel: `--vt-z-dropdown` → `--vt-z-overlay` (keep the in-dialog
`--vt-z-toast` rule). Same for `VtPopover.vue`'s panel. e2e: phone-width fixture with a fixed bottom bar at
`--vt-z-sticky`; `elementFromPoint` on the open menu item returns the item.
ventTask then drops `.vt-dropdown__panel[class][class]` from `resources/css/app.css`.

## 2. `VtTooltip`
Props `text?`, `placement?: top|right|bottom|left` (default top), `delay?` (ms, hover only),
`offset?` (default 8), `disabled?`. Slots `default` (trigger), `content`. Mouse hover only (not touch), opens
at once on keyboard focus; short close delay, hovering the bubble keeps it open (WCAG 1.4.13); Escape closes
(`preventDefault`). Merges `aria-describedby` onto the trigger. Teleported, fixed, flips, clamped to the
viewport; overlay layer (toast inside a dialog); no fade under reduced motion. Look as ventTask's
`.shell__tip` (`resources/js/layouts/AppShell.vue`): surface-3, border, radius-sm, type-caption,
elevation-popover.

## 3. `VtMenu` submenus
`VtMenuItem` gains `children?: VtMenuItem[]` and `checked?: boolean` (→ `menuitemradio`). Internal recursive
`VtMenuSubmenu` panel (teleported); parent row `aria-haspopup="menu"`, `aria-expanded`, chevron-right.
Keys: ArrowRight/Enter/Space open + focus the first item; ArrowLeft/Escape close + refocus the parent;
Tab closes all. Hover intent ~120 ms; opens right, flips left. `select` emits the leaf. `VtDropdown` needs a
provide/inject so pointerdown/focusout inside teleported subpanels don't close it, and `onPanelClick`
ignores `[aria-haspopup]` rows. ventTask's local version: `ContextMenu` + `.menu-surface` in `app.css`.

## 4. `VtPopover` teleport
New `teleport?: boolean` (default false — unchanged behaviour). When true: fixed from the trigger rect with
the existing placements (bottom-start/-end, top-start), flips bottom↔top, clamped horizontally, repositions
on resize/scroll; outside-click and Escape cover the panel; Tab past the end closes and moves focus after the
trigger. ventTask's workspace switcher can then move back from `VtDropdown` to `VtPopover`.

## 5. Follow-up 2.5.1 — `VtTooltip` that does not describe
ventTask review (2026-12-01): `VtTooltip` always merges its id into the trigger's `aria-describedby`. On an
icon-only rail item the tooltip repeats the accessible name, so NVDA / VoiceOver read it twice ("Launch · 4
open, link, Launch · 4 open"). Add `describe?: boolean` (default true); with `false` the bubble stays visual
only (no `aria-describedby`; the bubble keeps `role="tooltip"` but is not referenced). Unit test: with
`describe=false` the trigger has no `aria-describedby`, including after `disabled` toggles. Patch release
2.5.1, tag `v2.5.1`.

## After the release
ventTask: bump `@venture-co-group/ui` to 2.5.0, replace the local tooltip, ContextMenu and the z-index
override, close H48.
