/**
 * M7.11 (Figma 167:26638, dev notes 1–2): the presence row's sentence and the remote carets' look.
 * - "Anna is editing" / "Anna and Bence are editing" / "Anna, Bence and 2 others are editing": one
 *   sentence per key (ICU plural on the count), the names joined by the locale's own list form (Intl).
 * - While reconnecting: "Anna and Bence (last seen 20 seconds ago)" (Intl relative time).
 * - One caret colour per person from design tokens; the name label above the caret (hidden on a
 *   phone by CSS); a selection is a 28 % tint of the same colour. The name is text, never HTML.
 */
type Translate = (key: string, values?: Record<string, string | number | Date>) => string

/**
 * Distinct colours from @venture-co-group/design, in the order people arrive (accent first, as in
 * Figma). Only tokens that follow the theme: the name label's text (bg/base) stays readable on them
 * in dark and light alike (≥ 4.5:1); a fifth person shares the first colour.
 */
export const CARET_COLORS = ['var(--vt-accent)', 'var(--vt-status-success)', 'var(--vt-status-warning)', 'var(--vt-status-info)'] as const

/** At most this many names before "and N others". */
const SHOWN = 2

function names(locale: string, people: readonly string[], t: Translate): string {
  const shown = people.length > SHOWN + 1 ? [...people.slice(0, SHOWN), t('collab.crdt.others', { count: people.length - SHOWN })] : [...people]
  try {
    return new Intl.ListFormat(locale, { style: 'long', type: 'conjunction' }).format(shown)
  } catch {
    return new Intl.ListFormat('en', { style: 'long', type: 'conjunction' }).format(shown)
  }
}

/** The presence row's text; `lastSeenSeconds` while reconnecting. Empty when nobody else is there. */
export function presenceText(t: Translate, locale: string, people: readonly string[], lastSeenSeconds?: number): string {
  if (people.length === 0) return ''
  const list = names(locale, people, t)
  if (lastSeenSeconds !== undefined) {
    const ago = new Intl.RelativeTimeFormat(locale, { numeric: 'always' }).format(-Math.max(1, Math.round(lastSeenSeconds)), 'second')
    return t('collab.crdt.lastSeen', { names: list, ago })
  }
  return t('collab.crdt.editing', { count: people.length, names: list })
}

const known = new Set<string>(CARET_COLORS)
const colorOf = (user: Record<string, unknown>): string => (typeof user.color === 'string' && known.has(user.color) ? user.color : CARET_COLORS[0])

/** A remote caret for Tiptap's CollaborationCaret: a 2 px bar in the person's colour, the name above it. */
export function caretElement(user: Record<string, unknown>): HTMLElement {
  const caret = document.createElement('span')
  caret.className = 'crdt-caret'
  caret.setAttribute('aria-hidden', 'true')
  caret.style.setProperty('--crdt-caret', colorOf(user))
  const label = document.createElement('span')
  label.className = 'crdt-caret__label'
  label.textContent = typeof user.name === 'string' ? user.name : ''
  caret.append(label)
  return caret
}

/** A remote selection: 28 % of the person's colour. */
export function selectionAttrs(user: Record<string, unknown>): { class: string; style: string } {
  return { class: 'crdt-selection', style: `background-color: color-mix(in srgb, ${colorOf(user)} 28%, transparent)` }
}
