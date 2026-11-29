import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import ContextMenu from './ContextMenu.vue'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'

const items: ContextMenuItem[] = [
  { key: 'open', label: 'Open', icon: 'eye', shortcut: '↵' },
  { key: 'convert', label: 'Convert to', icon: 'layers', heading: 'Convert to', children: [{ key: 'task', label: 'Task', checked: true }, { key: 'milestone', label: 'Milestone' }] },
  { key: 'delete', label: 'Delete', icon: 'trash', danger: true, divider: true },
]

function render() {
  return mount(ContextMenu, { attachTo: document.body, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
}
const menu = () => document.querySelector<HTMLElement>('[data-testid="context-menu"]')
const rows = (el: Element | null) => [...(el?.querySelectorAll<HTMLElement>(':scope > [role="menuitem"], :scope > [role="menuitemradio"]') ?? [])]
const key = (key: string) => document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))

// Registered first, so it runs after the auto-unmount (after-hooks run in reverse).
afterEach(() => {
  useContextMenu().close()
  document.body.innerHTML = ''
})
enableAutoUnmount(afterEach)

describe('ContextMenu (B9, Figma 129:12777)', () => {
  it('is teleported to body at the pointer, on the menu surface, focus on the first item', async () => {
    render()
    useContextMenu().openAt(120, 80, items, vi.fn(), null)
    await nextTick()
    await nextTick()
    expect(menu()!.parentElement).toBe(document.body)
    expect(menu()!.getAttribute('role')).toBe('menu')
    expect(menu()!.classList).toContain('menu-surface')
    expect(menu()!.style.left).toBe('120px')
    expect(rows(menu()).map((r) => r.textContent?.trim())).toEqual(['Open↵', 'Convert to', 'Delete'])
    expect(document.activeElement).toBe(rows(menu())[0])
    expect(rows(menu())[2]!.classList).toContain('is-danger')
  })

  it('walks with the arrows, opens the submenu with → and picks with Enter', async () => {
    const select = vi.fn()
    render()
    useContextMenu().openAt(10, 10, items, select, null)
    await nextTick()
    await nextTick()
    key('ArrowDown')
    expect(document.activeElement).toBe(rows(menu())[1])
    expect(rows(menu())[1]!.getAttribute('aria-haspopup')).toBe('menu')
    key('ArrowRight')
    await nextTick()
    await nextTick()
    const sub = document.querySelector('[data-testid="context-submenu"]')
    expect(sub?.querySelector('.menu-surface__heading')?.textContent).toBe('Convert to')
    expect(document.activeElement).toBe(rows(sub)[0])
    expect(rows(sub)[0]!.getAttribute('aria-checked')).toBe('true')
    key('ArrowDown')
    key('Enter')
    expect(select).toHaveBeenCalledWith(expect.objectContaining({ key: 'milestone' }))
    await nextTick()
    expect(menu()).toBeNull()
  })

  it('← closes the submenu, Esc closes the menu and returns focus to the row', async () => {
    const row = document.body.appendChild(document.createElement('button'))
    render()
    useContextMenu().openAt(10, 10, items, vi.fn(), row)
    await nextTick()
    await nextTick()
    key('ArrowDown')
    key('ArrowRight')
    await nextTick()
    await nextTick()
    key('ArrowLeft')
    await nextTick()
    expect(document.querySelector('[data-testid="context-submenu"]')).toBeNull()
    expect(document.activeElement).toBe(rows(menu())[1])
    key('Escape')
    await nextTick()
    expect(menu()).toBeNull()
    expect(document.activeElement).toBe(row)
  })

  it('closes on an outside click without choosing', async () => {
    const select = vi.fn()
    render()
    useContextMenu().openAt(10, 10, items, select, null)
    await nextTick()
    await nextTick()
    document.body.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }))
    await nextTick()
    expect(menu()).toBeNull()
    expect(select).not.toHaveBeenCalled()
  })
})
