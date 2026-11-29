import { afterEach, describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { DOMWrapper, enableAutoUnmount, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import WorkspaceSwitcher from './WorkspaceSwitcher.vue'
import type { WorkspaceItem } from '@/shell'

const LinkStub = defineComponent({
  props: { href: { type: String, required: true } },
  setup: (props, { slots, attrs }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
})

const alpha: WorkspaceItem = { id: 'A', slug: 'alpha', name: 'Alpha Studio', role: 'owner' }
const bravo: WorkspaceItem = { id: 'B', slug: 'bravo', name: 'Bravo', role: 'admin' }
const charlie: WorkspaceItem = { id: 'C', slug: 'charlie', name: 'Charlie', role: 'member' }
const delta: WorkspaceItem = { id: 'D', slug: 'delta', name: 'Delta Client', role: 'guest' }

function render(props: Record<string, unknown> = {}, locale = 'en') {
  return mount(WorkspaceSwitcher, {
    attachTo: document.body,
    props: { current: alpha, workspaces: [alpha, bravo, charlie, delta], ...props },
    global: { provide: { [I18N_KEY as symbol]: createI18n(locale) }, stubs: { Link: LinkStub } },
  })
}

async function settle() {
  for (let i = 0; i < 4; i++) await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}

/** The panel is teleported to <body> (B8): look for it there. */
const panel = () => new DOMWrapper(document.querySelector('[data-testid="switcher-panel"]') as HTMLElement)

enableAutoUnmount(afterEach)

afterEach(() => {
  document.body.innerHTML = ''
})

describe('WorkspaceSwitcher (Figma 112:1176)', () => {
  it('shows the current workspace and its role on the trigger', () => {
    const w = render()
    const trigger = w.get('[data-testid="switcher-trigger"]')
    expect(trigger.text()).toContain('Alpha Studio')
    expect(trigger.text()).toContain('Owner')
  })

  it('returns focus to the trigger when closed from outside (⌘⇧W) with focus in the panel', async () => {
    const w = render({ open: true })
    await settle()
    expect(document.querySelector('.switcher__panel')?.contains(document.activeElement)).toBe(true)
    await w.setProps({ open: false })
    await settle()
    expect(document.activeElement?.getAttribute('data-testid')).toBe('switcher-trigger')
  })

  it('lists every membership with its role, the current one marked', async () => {
    const w = render({ open: true })
    await settle()
    const rows = panel().findAll('[data-switcher-item]').filter((r) => r.attributes('href')?.startsWith('/w/'))
    expect(rows.map((r) => r.attributes('href'))).toEqual(['/w/alpha', '/w/bravo', '/w/charlie', '/w/delta'])
    expect(rows.map((r) => r.find('.switcher__role').text())).toEqual(['Owner', 'Admin', 'Member', 'Guest'])
    expect(rows[0]!.attributes('aria-current')).toBe('page')
    expect(rows[1]!.attributes('aria-current')).toBeUndefined()
  })

  it('shows unread counts with a spoken label, and nothing for zero', async () => {
    const w = render({ open: true, unread: { B: 3, C: 0 } })
    await settle()
    const badges = panel().findAll('[data-testid="switcher-unread"]')
    expect(badges).toHaveLength(1)
    expect(badges[0]!.text()).toContain('3')
    expect(badges[0]!.find('.switcher__sr').text()).toBe('3 unread')
  })

  it('lists pending invitations apart from memberships', async () => {
    const w = render({ open: true, invitations: [{ id: 'I', name: 'Echo Agency', href: '/invitations/I' }] })
    await settle()
    expect(panel().text()).toContain('Pending invitations')
    const invite = panel().get('a[href="/invitations/I"]')
    expect(invite.text()).toContain('Echo Agency')
    expect(invite.text()).toContain('Invitation pending')
  })

  it('offers workspace creation', async () => {
    const w = render({ open: true })
    await settle()
    expect(panel().get('a[href="/workspaces/new"]').text()).toContain('Create workspace')
  })

  it('opens on the current workspace and is walkable with the arrow keys, Home and End', async () => {
    const w = render({ current: bravo, open: true })
    await settle()
    expect(document.activeElement?.getAttribute('href')).toBe('/w/bravo')

    const list = panel().get('.switcher__panel')
    await list.trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement?.getAttribute('href')).toBe('/w/charlie')
    await list.trigger('keydown', { key: 'End' })
    expect(document.activeElement?.getAttribute('href')).toBe('/workspaces/new')
    await list.trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement?.getAttribute('href')).toBe('/w/alpha')
    await list.trigger('keydown', { key: 'ArrowUp' })
    expect(document.activeElement?.getAttribute('href')).toBe('/workspaces/new')
    await list.trigger('keydown', { key: 'Home' })
    expect(document.activeElement?.getAttribute('href')).toBe('/w/alpha')
  })

  it('asks to close when a workspace is chosen', async () => {
    const w = render({ open: true })
    await settle()
    await panel().get('a[href="/w/bravo"]').trigger('click')
    expect(w.emitted('update:open')?.at(-1)).toEqual([false])
  })

  it('is teleported out of the sidebar and does not steal focus while closed (B8)', async () => {
    const w = render()
    await settle()
    expect(document.querySelector('.switcher__panel')).toBeNull()
    expect(document.activeElement).toBe(document.body)
    await w.setProps({ open: true })
    await settle()
    const el = document.querySelector('[data-testid="switcher-panel"]')!
    expect(el.parentElement).toBe(document.body)
    expect(w.element.contains(el)).toBe(false)
  })

  it('speaks the role in the user language', () => {
    expect(render({}, 'de').get('[data-testid="switcher-trigger"]').text()).toContain('Inhaber')
  })
})
