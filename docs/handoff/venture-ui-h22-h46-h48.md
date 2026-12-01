# Handoff → venture-ui: H22, H46, H48 (2.6.0)

Owner decision 2026-12-01 (ventTask HUMAN-QUEUE H22, H46, H48): „csináld meg”. Must run from a Claude Code
session opened in `venture-ui` (the ventTask write guard blocks shared packages). Default branch `master`,
current 2.5.1 → **2.6.0**. Release pattern and publishing as in `venture-ui-h48.md` (one `feat: ui 2.6.0 — …`
commit, CHANGELOG + README, PR, merge, tag `v2.6.0` → publish workflow). Tokens only; tests first.

## 1. H46 — portal roots carry the body font (open PR #22, `fix/portal-root-body-font`)
The teleported roots of `VtDropdown` / `VtMenu` panels, `VtModal` and `VtDrawer` set the body font
(`--vt-font-body`, `--vt-type-body-m`) and `--vt-text-primary` themselves, so a product whose `<body>` is not
token-styled does not fall back to the browser serif. PR #22 was cut from 2.4.x: rebase it on `master`
(now 2.5.1, which added more teleported panels: `VtTooltip`, `VtMenu` submenus, `VtPopover teleport`) and
cover those too. The note "an unrelated `VtAppIcon` test is red on master" was from 2.4 — check it is green
now. Either merge #22 into this release or close it and carry the change here.

## 2. H22 — `VtCommandPalette` header slot and kept query
- A `header` slot above the results (ventTask shows the Figma `112:2417` chips "This workspace / All
  workspaces" there). Keyboard: the slot's controls are reachable by Tab from the input and back;
  ↑ / ↓ keep moving in the results.
- Keep the typed query when the palette is reopened (opt-in prop `keepQuery?: boolean`, default false — today's
  behaviour unchanged); select-all on reopen so typing replaces it.
- Unit tests + harness fixture.

## 3. H48 — pointer-anchored context menu
ventTask's local `ContextMenu` (right-click / long-press menu) could not move to `VtMenu`: VtMenu is anchored
to its own trigger, and `VtMenuItem` has no icon, shortcut, meta, divider, section heading or test id.
- `VtMenuItem` gains optional `icon?: string` (VtIcon name), `shortcut?: string` (shown with `VtKbd`
  semantics, `mod` → ⌘ / Ctrl), `meta?: string` (secondary text right-aligned), `testId?: string`
  (`data-testid` on the row), and item kinds `{ type: 'divider' }` and `{ type: 'section', label }`
  (non-focusable, `role="separator"` / `role="presentation"` + group labelling).
- New `VtContextMenu`: opens at a point (`open(x, y)` / `v-model:open` + `x`, `y` props), teleported, fixed,
  flips and clamps to the viewport, overlay layer; keyboard as `VtMenu` (incl. 2.5.0 submenus via
  `children`, `checked`); focus moves into the menu and returns to the invoker on close; Escape / outside
  click / scroll close. Optional `header` slot (ventTask shows a task title block there).
- ventTask's current behaviour to match: `resources/js/components/ContextMenu.vue`, `useContextMenu`, and
  the `.menu-surface` look in `resources/css/app.css` (8 px padding, 2 px gap, 36 px rows, 12 px radius,
  16 px icons, Elevation/Popover, surface/1, border/subtle).
- Unit tests + a harness fixture + an e2e spec (keyboard, flip near the edge, submenu).

## After the release
ventTask bumps to 2.6.0, moves the context menus to `VtContextMenu`, uses the palette header slot and
`keepQuery`, and closes H22, H46, H48.
