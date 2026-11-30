import { onBeforeUnmount, onMounted } from 'vue'

/**
 * Keyboard shortcuts (UI/UX plan §9). A combo is `mod+shift+w`, `mod+z`, `q`: `mod` is ⌘ on macOS and
 * Ctrl elsewhere. A sequence is two plain keys typed within a second: `g w` ("go to workspace", H16 —
 * browsers keep ⌘⇧W for themselves). Single-key shortcuts and sequences never fire while the user
 * types in a field; modifier combos do, unless the binding says `inInputs: false` (⌘Z belongs to
 * the field's own text undo).
 */
export type HotkeyHandler = (event: KeyboardEvent) => void
export type Hotkeys = Record<string, HotkeyHandler | { handler: HotkeyHandler; inInputs?: boolean }>

export const isMacPlatform = (): boolean => typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform)

const MODIFIERS = ['mod', 'shift', 'alt'] as const

function keyMatches(event: KeyboardEvent, key: string): boolean {
  if (/^[a-z]$/.test(key)) return event.code === `Key${key.toUpperCase()}`
  if (/^[0-9]$/.test(key)) return event.code === `Digit${key}`
  return event.key.toLowerCase() === key
}

export function matchesCombo(event: KeyboardEvent, combo: string, isMac = isMacPlatform()): boolean {
  const parts = combo.toLowerCase().split('+')
  const key = parts.pop() ?? ''
  const wants = new Set(parts)
  const mod = isMac ? event.metaKey : event.ctrlKey
  const other = isMac ? event.ctrlKey : event.metaKey
  if (mod !== wants.has('mod') || other) return false
  // A punctuation key (`?`) is typed with Shift on most layouts and without it on some: the
  // character decides, not the Shift key.
  const punctuation = key.length === 1 && !/[a-z0-9]/.test(key)
  if ((!punctuation && event.shiftKey !== wants.has('shift')) || event.altKey !== wants.has('alt')) return false
  return keyMatches(event, key)
}

export function isTyping(target: EventTarget | null): boolean {
  const element = target as HTMLElement | null
  return !!element?.closest?.("input, textarea, select, [contenteditable=''], [contenteditable='true']")
}

const hasModifier = (combo: string) => MODIFIERS.some((m) => m !== 'shift' && combo.toLowerCase().split('+').includes(m))

const SEQUENCE_MS = 1000

export function useHotkeys(map: Hotkeys): void {
  let pending: { key: string; at: number } | null = null

  const onKeydown = (event: KeyboardEvent) => {
    if (event.defaultPrevented || event.isComposing) return

    // Two-key sequences: the first key arms, the second (within a second) fires.
    if (!event.metaKey && !event.ctrlKey && !event.altKey && !event.shiftKey && !isTyping(event.target)) {
      const armed = pending !== null && Date.now() - pending.at <= SEQUENCE_MS ? pending.key : null
      pending = null
      for (const [combo, binding] of Object.entries(map)) {
        const [first, second] = combo.split(' ')
        if (second === undefined || first === undefined) continue
        if (armed === first && matchesCombo(event, second)) {
          event.preventDefault()
          ;(typeof binding === 'function' ? binding : binding.handler)(event)
          return
        }
        if (matchesCombo(event, first)) pending = { key: first, at: Date.now() }
      }
    }

    for (const [combo, binding] of Object.entries(map)) {
      if (combo.includes(' ')) continue
      const { handler, inInputs } = typeof binding === 'function' ? { handler: binding, inInputs: undefined } : binding
      if (!matchesCombo(event, combo)) continue
      if (isTyping(event.target) && !(inInputs ?? hasModifier(combo))) continue
      event.preventDefault()
      handler(event)
      return
    }
  }
  onMounted(() => document.addEventListener('keydown', onKeydown))
  onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
}

/**
 * The one shortcut registry (M6.1, U1): every keyboard shortcut of the app is listed here once —
 * the settings modal's "Keyboard shortcuts" tab and the `?` sheet are generated from it, and
 * components bind their handlers by id (useShortcuts), so the list can never drift from what works.
 * `keys` uses the combo syntax above (`mod+k`, `g m`); a row may show several alternatives.
 * `bind: false` rows are handled by their component (list navigation, the editor) and only listed.
 */
export type ShortcutGroup = 'navigation' | 'tasks' | 'list' | 'editor'

export interface ShortcutDef {
  id: string
  group: ShortcutGroup
  keys: string[]
  bind?: false
}

// The ? sheet's columns (Figma 137:17730): Navigation · Tasks · Lists & boards · Editor.
export const SHORTCUT_GROUPS: ShortcutGroup[] = ['navigation', 'tasks', 'list', 'editor']

export const SHORTCUTS: ShortcutDef[] = [
  { id: 'goMyDay', group: 'navigation', keys: ['g m'] },
  { id: 'goInbox', group: 'navigation', keys: ['g i'] },
  { id: 'switchWorkspace', group: 'navigation', keys: ['g w'] },
  { id: 'search', group: 'navigation', keys: ['mod+k'], bind: false },
  { id: 'sidebar', group: 'navigation', keys: ['['] },
  { id: 'settings', group: 'navigation', keys: ['mod+,'] },
  { id: 'help', group: 'navigation', keys: ['?'] },
  // M6.4 U7: focus mode; T5: T starts / stops the timer on the open task (the panel binds it).
  { id: 'focusMode', group: 'navigation', keys: ['f'] },
  // M6.9: "Ask ventTask" (only where the workspace turned the assistant on).
  { id: 'assistant', group: 'navigation', keys: ['mod+j'] },
  { id: 'quickAdd', group: 'tasks', keys: ['q'] },
  { id: 'listComplete', group: 'tasks', keys: ['space', 'x'], bind: false },
  { id: 'timer', group: 'tasks', keys: ['t'], bind: false },
  // M6.2: part A's ⌘D (the open task), U3 a new tab, U1 the selection.
  { id: 'duplicate', group: 'tasks', keys: ['mod+d'], bind: false },
  { id: 'listNewTab', group: 'list', keys: ['mod+enter'], bind: false },
  { id: 'listExtend', group: 'list', keys: ['shift+arrowup', 'shift+arrowdown'], bind: false },
  { id: 'listClear', group: 'list', keys: ['escape'], bind: false },
  { id: 'listMove', group: 'list', keys: ['arrowup', 'arrowdown'], bind: false },
  { id: 'listOpen', group: 'list', keys: ['enter'], bind: false },
  { id: 'listReorder', group: 'list', keys: ['mod+arrowup', 'mod+arrowdown'], bind: false },
  { id: 'listSection', group: 'list', keys: ['mod+arrowleft', 'mod+arrowright'], bind: false },
  { id: 'projectReorder', group: 'list', keys: ['alt+arrowup', 'alt+arrowdown'], bind: false },
  { id: 'contextMenu', group: 'list', keys: ['shift+f10'], bind: false },
  { id: 'editorLink', group: 'editor', keys: ['mod+k'], bind: false },
  { id: 'editorSend', group: 'editor', keys: ['mod+enter'], bind: false },
  { id: 'undo', group: 'editor', keys: ['mod+z'] },
]

export function shortcutById(id: string): ShortcutDef {
  const def = SHORTCUTS.find((s) => s.id === id)
  if (!def) throw new Error(`Unknown shortcut: ${id}`)
  return def
}

const KEY_NAMES: Record<string, string> = { arrowup: '↑', arrowdown: '↓', arrowleft: '←', arrowright: '→', enter: '↵', space: '␣', escape: 'Esc' }
// Dev note (137:18037): a Mac shows ⌘ ⌥ ⇧, everything else Ctrl Alt Shift.
const MODIFIER_NAMES: Record<string, [mac: string, other: string]> = { mod: ['⌘', 'Ctrl'], alt: ['⌥', 'Alt'], shift: ['⇧', 'Shift'] }

/** The keys of one combo as shown on keycaps: `mod+k` → ⌘ K (macOS) or Ctrl K; `g m` → G, M (a sequence). */
export function keycaps(combo: string, isMac = isMacPlatform()): string[] {
  return combo.split(' ').flatMap((step) =>
    step.split('+').map((part) => {
      const modifier = MODIFIER_NAMES[part]
      if (modifier) return isMac ? modifier[0] : modifier[1]
      return KEY_NAMES[part] ?? (part.length === 1 ? part.toUpperCase() : part.replace(/^f(\d+)$/, 'F$1'))
    }),
  )
}

/** Binds handlers to registry ids (each id's first combo; `bind: false` rows cannot be bound here). */
export function useShortcuts(handlers: Record<string, Hotkeys[string]>): void {
  const map: Hotkeys = {}
  for (const [id, handler] of Object.entries(handlers)) {
    const def = shortcutById(id)
    if (def.bind === false) throw new Error(`Shortcut ${id} is handled by its component`)
    for (const combo of def.keys) map[combo] = handler
  }
  useHotkeys(map)
}
