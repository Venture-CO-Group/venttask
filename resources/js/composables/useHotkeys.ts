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
  if (event.shiftKey !== wants.has('shift') || event.altKey !== wants.has('alt')) return false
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
