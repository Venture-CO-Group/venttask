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
}

interface State {
  open: boolean
  x: number
  y: number
  items: ContextMenuItem[]
  onSelect: ((item: ContextMenuItem) => void) | null
  /** Where focus returns when the menu closes. */
  origin: HTMLElement | null
}

const state = reactive<State>({ open: false, x: 0, y: 0, items: [], onSelect: null, origin: null })

function openAt(x: number, y: number, items: ContextMenuItem[], onSelect: (item: ContextMenuItem) => void, origin: HTMLElement | null) {
  Object.assign(state, { open: true, x, y, items, onSelect, origin })
}

function close() {
  const origin = state.origin
  Object.assign(state, { open: false, items: [], onSelect: null, origin: null })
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
