import { reactive } from 'vue'
import type { VtIconName } from '@venture-co-group/ui'
import { isTyping } from './useHotkeys'

/**
 * The app's right-click menu (M6.0 B9 skeleton, Figma 129:12777; the items come in M6.2). A target
 * binds `contextMenuHandlers(items, onSelect)`: right-click opens our menu at the pointer — the browser's
 * never appears there — and Shift+F10 or the Menu key opens it under the focused element. Text fields
 * and the editor keep the native menu. One menu for the whole app (ContextMenu.vue, in the shell).
 */
export interface ContextMenuItem {
  key: string
  label: string
  icon?: VtIconName
  /** A shortcut hint shown on the right (not spoken: aria-keyshortcuts carries it). */
  shortcut?: string
  danger?: boolean
  /** A divider above this item. */
  divider?: boolean
  /** A submenu (opens on hover after 120 ms or on →; flips left without room). */
  children?: ContextMenuItem[]
  /** The submenu's overline heading. */
  heading?: string
  /** Shown checked (a choice in a submenu). */
  checked?: boolean
  /** A value shown on the right, e.g. the current language of a "Language" submenu (M6.1). */
  meta?: string
  /** Stable hook for tests (data-testid). */
  testid?: string
  /** M6.5: an overline heading above this item (a group inside the menu, e.g. "Task templates"). */
  section?: string
  /** Shown but not chosen (e.g. "No task templates yet"). */
  disabled?: boolean
}

/** M6.1 avatar menu: a heading block above the items (name, e-mail, an out-of-office badge). */
export interface ContextMenuHeader {
  title: string
  subtitle?: string
  badge?: string
}

export interface ContextMenuOptions {
  header?: ContextMenuHeader | null
  /** `end`: x is the menu's right edge (a menu under a button at the right of the topbar). */
  align?: 'start' | 'end'
  /** Accessible name of the menu. */
  label?: string
}

interface State {
  open: boolean
  x: number
  y: number
  items: ContextMenuItem[]
  onSelect: ((item: ContextMenuItem) => void) | null
  /** Where focus returns when the menu closes. */
  origin: HTMLElement | null
  header: ContextMenuHeader | null
  align: 'start' | 'end'
  label: string | null
}

const state = reactive<State>({ open: false, x: 0, y: 0, items: [], onSelect: null, origin: null, header: null, align: 'start', label: null })

function openAt(x: number, y: number, items: ContextMenuItem[], onSelect: (item: ContextMenuItem) => void, origin: HTMLElement | null, options: ContextMenuOptions = {}) {
  Object.assign(state, { open: true, x, y, items, onSelect, origin, header: options.header ?? null, align: options.align ?? 'start', label: options.label ?? null })
}

function close() {
  const origin = state.origin
  Object.assign(state, { open: false, items: [], onSelect: null, origin: null, header: null, align: 'start', label: null })
  return origin
}

export function useContextMenu() {
  return { state, openAt, close }
}

export function contextMenuHandlers(items: () => ContextMenuItem[], onSelect: (item: ContextMenuItem) => void) {
  return {
    onContextmenu(event: MouseEvent) {
      if (isTyping(event.target)) return // text fields, the comment editor, the description: native menu
      const list = items()
      if (list.length === 0) return
      event.preventDefault()
      openAt(event.clientX, event.clientY, list, onSelect, event.currentTarget as HTMLElement | null)
    },
    onKeydown(event: KeyboardEvent) {
      const wants = (event.key === 'F10' && event.shiftKey) || event.key === 'ContextMenu'
      if (!wants || isTyping(event.target)) return
      const list = items()
      if (list.length === 0) return
      event.preventDefault()
      const origin = event.currentTarget as HTMLElement
      const box = origin.getBoundingClientRect()
      openAt(box.left, box.bottom, list, onSelect, origin)
    },
  }
}
