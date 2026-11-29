import { afterEach, describe, expect, it, vi } from 'vitest'
import { contextMenuHandlers, useContextMenu, type ContextMenuItem } from './useContextMenu'

const items: ContextMenuItem[] = [{ key: 'open', label: 'Open' }]

afterEach(() => useContextMenu().close())

function event(type: 'contextmenu' | 'keydown', target: HTMLElement, init: KeyboardEventInit & MouseEventInit = {}) {
  const e = type === 'contextmenu' ? new MouseEvent(type, { bubbles: true, cancelable: true, ...init }) : new KeyboardEvent(type, { bubbles: true, cancelable: true, ...init })
  Object.defineProperty(e, 'target', { value: target })
  Object.defineProperty(e, 'currentTarget', { value: target })
  return e
}

describe('useContextMenu (B9)', () => {
  it('opens our menu at the pointer instead of the browser menu', () => {
    const select = vi.fn()
    const { onContextmenu } = contextMenuHandlers(() => items, select)
    const row = document.createElement('div')
    const e = event('contextmenu', row, { clientX: 120, clientY: 80 })
    onContextmenu(e as MouseEvent)
    expect(e.defaultPrevented).toBe(true)
    const { state } = useContextMenu()
    expect(state.open).toBe(true)
    expect(state.x).toBe(120)
    expect(state.y).toBe(80)
    expect(state.items).toEqual(items)
    state.onSelect?.(items[0]!)
    expect(select).toHaveBeenCalledWith(items[0])
  })

  it('leaves the native menu in text fields and the editor', () => {
    const { onContextmenu } = contextMenuHandlers(() => items, vi.fn())
    for (const tag of ['input', 'textarea']) {
      const e = event('contextmenu', document.createElement(tag))
      onContextmenu(e as MouseEvent)
      expect(e.defaultPrevented).toBe(false)
    }
    const editor = document.createElement('div')
    editor.setAttribute('contenteditable', 'true')
    const inside = editor.appendChild(document.createElement('p'))
    const e = event('contextmenu', inside)
    onContextmenu(e as MouseEvent)
    expect(e.defaultPrevented).toBe(false)
    expect(useContextMenu().state.open).toBe(false)
  })

  it('opens from the keyboard with Shift+F10 and the Menu key, under the focused row', () => {
    const { onKeydown } = contextMenuHandlers(() => items, vi.fn())
    const row = document.createElement('div')
    row.getBoundingClientRect = () => new DOMRect(40, 200, 300, 44)
    const shiftF10 = event('keydown', row, { key: 'F10', shiftKey: true })
    onKeydown(shiftF10 as KeyboardEvent)
    expect(shiftF10.defaultPrevented).toBe(true)
    expect(useContextMenu().state).toMatchObject({ open: true, x: 40, y: 244, origin: row })
    useContextMenu().close()
    const menuKey = event('keydown', row, { key: 'ContextMenu' })
    onKeydown(menuKey as KeyboardEvent)
    expect(useContextMenu().state.open).toBe(true)
    const other = event('keydown', row, { key: 'F10' })
    useContextMenu().close()
    onKeydown(other as KeyboardEvent)
    expect(useContextMenu().state.open).toBe(false)
  })

  it('opens nothing when no item applies', () => {
    const { onContextmenu } = contextMenuHandlers(() => [], vi.fn())
    const e = event('contextmenu', document.createElement('div'))
    onContextmenu(e as MouseEvent)
    expect(e.defaultPrevented).toBe(false)
    expect(useContextMenu().state.open).toBe(false)
  })
})
