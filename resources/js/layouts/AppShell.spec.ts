import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import type { ShellProps, WorkspaceItem } from '@/shell'

const shell = vi.hoisted(() => ({ value: null as ShellProps | null }))
const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { shell: shell.value } }),
    router: { post },
    Link: vue.defineComponent({
      props: { href: { type: String, required: true } },
      setup: (props, { slots, attrs }) => () => vue.h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
  }
})

const AppShell = (await import('./AppShell.vue')).default

const alpha: WorkspaceItem = { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' }
const bravo: WorkspaceItem = { id: 'B', slug: 'bravo', name: 'Bravo', role: 'guest' }

function setViewport(width: number) {
  window.matchMedia = ((query: string) => {
    const min = Number(query.match(/min-width:\s*([\d.]+)px/)?.[1] ?? 0)
    const max = Number(query.match(/max-width:\s*([\d.]+)px/)?.[1] ?? Infinity)
    return { matches: width >= min && width <= max, addEventListener: () => {}, removeEventListener: () => {} }
  }) as unknown as typeof window.matchMedia
}

function render(workspace: WorkspaceItem = alpha, locale = 'en') {
  return mount(AppShell, {
    attachTo: document.body,
    props: { workspace, title: 'My Day', active: 'myDay' },
    slots: { default: () => h('p', { 'data-testid': 'page' }, 'content') },
    global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } },
  })
}

const press = (init: KeyboardEventInit) =>
  document.body.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init }))

// Every mounted shell listens on document: unmount each one after its test.
enableAutoUnmount(afterEach)

beforeEach(() => {
  vi.spyOn(navigator, 'platform', 'get').mockReturnValue('Linux x86_64')
  shell.value = { user: { sub: 'sub-ada', name: 'Ada Lovelace' }, workspaces: [alpha, bravo] }
  setViewport(1440)
  useToast().clear()
})

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('AppShell (Figma 112:736)', () => {
  it('lays out sidebar, topbar and content with the task GlowLine on top', () => {
    const w = render()
    expect(w.find('.shell__sidebar').exists()).toBe(true)
    expect(w.get('.shell__topbar h1').text()).toBe('My Day')
    expect(w.get('main#main').find('[data-testid="page"]').exists()).toBe(true)
    expect(w.get('main#main').element.firstElementChild?.getAttribute('style') ?? '').toContain('--vt-app-task')
    expect(w.find('.shell__tabbar').exists()).toBe(false)
  })

  it('links My Day and keeps not-yet-built places visible but not clickable', () => {
    const w = render()
    expect(w.get('a.shell__item[href="/w/alpha"]').attributes('aria-current')).toBe('page')
    const unavailable = w.findAll('.shell__item.is-unavailable')
    expect(unavailable.length).toBeGreaterThan(0)
    for (const item of unavailable) {
      expect(item.element.tagName).toBe('SPAN')
      expect(item.attributes('aria-disabled')).toBe('true')
    }
  })

  it('shows the signed-in user and how many workspaces they have', () => {
    const footer = render().get('.shell__user')
    expect(footer.text()).toContain('Ada Lovelace')
    expect(footer.text()).toContain('2 workspaces')
  })

  it('gives a guest no Members, Import or Settings, and the guest card instead', () => {
    const owner = render(alpha)
    expect(owner.text()).toContain('Members')
    expect(owner.find('[data-testid="guest-card"]').exists()).toBe(false)
    owner.unmount()

    const guest = render(bravo)
    expect(guest.text()).not.toContain('Members')
    expect(guest.text()).not.toContain('Import')
    expect(guest.text()).not.toContain('Settings')
    expect(guest.get('[data-testid="guest-card"]').text()).toContain('You are a guest')
  })

  it('toggles the workspace switcher with G then W (H16: browsers keep ⌘⇧W)', async () => {
    const w = render()
    expect(document.querySelector('.vt-popover__panel')).toBeNull()
    press({ key: 'W', code: 'KeyW', ctrlKey: true, shiftKey: true })
    await nextTick()
    expect(document.querySelector('.vt-popover__panel')).toBeNull()
    press({ key: 'g', code: 'KeyG' })
    press({ key: 'w', code: 'KeyW' })
    await nextTick()
    await nextTick()
    expect(document.querySelector('.vt-popover__panel')).not.toBeNull()
    expect(w.findAll('[data-switcher-item]').length).toBe(3)
    ;(document.activeElement as HTMLElement | null)?.blur()
    press({ key: 'g', code: 'KeyG' })
    press({ key: 'w', code: 'KeyW' })
    await nextTick()
    await nextTick()
    expect(document.querySelector('.vt-popover__panel')).toBeNull()
  })

  it('undoes the latest change with ⌘Z while its toast is on screen', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ undone: true }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    render()
    const { useUndo } = await import('@/composables/useUndo')
    const host = mount(defineComponent({ setup: () => (useUndo().offer({ token: 'tok', title: 'Task deleted' }), () => null) }), {
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    press({ key: 'z', code: 'KeyZ', ctrlKey: true })
    await new Promise((r) => setTimeout(r, 0))
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/undo/tok', expect.objectContaining({ method: 'POST' }))
    host.unmount()
    vi.unstubAllGlobals()
  })

  it('hosts the toasts: at most 3, +N more, Escape for the newest', async () => {
    render()
    const { toast } = useToast()
    for (let i = 0; i < 5; i++) toast({ title: `T${i}`, duration: 0 })
    await nextTick()
    expect(document.querySelectorAll('.vt-toast')).toHaveLength(3)
    expect(document.querySelector('.vt-toasts__more')?.textContent).toContain('+2 more')
    press({ key: 'Escape' })
    expect(useToast().toasts).toHaveLength(4)
  })

  it('signs out through a POST', async () => {
    const w = render()
    await w.get('.shell__signout').trigger('click')
    expect(post).toHaveBeenCalledWith('/auth/logout')
  })

  it('collapses to an icon rail on tablets', () => {
    setViewport(900)
    const w = render()
    expect(w.classes()).toContain('is-rail')
    expect(w.find('.shell__app-name').exists()).toBe(false)
    expect(w.get('[data-testid="switcher-trigger"]').classes()).toContain('is-compact')
  })

  it('swaps the sidebar for a bottom tab bar on phones; Me opens the switcher as a bottom sheet', async () => {
    setViewport(390)
    const w = render()
    expect(w.find('.shell__sidebar').exists()).toBe(false)
    expect(document.querySelector('.vt-popover__trigger')).toBeNull()
    const tabs = w.get('.shell__tabbar')
    expect(tabs.findAll('.tabbar__tab')).toHaveLength(5)
    expect(tabs.get('a[href="/w/alpha"]').attributes('aria-current')).toBe('page')
    await tabs.findAll('button.tabbar__tab').at(-1)!.trigger('click') // Me
    await nextTick()
    await nextTick()
    const sheet = document.querySelector('[role="dialog"][aria-modal="true"]')
    expect(sheet?.getAttribute('data-side')).toBe('bottom')
    expect(sheet?.querySelectorAll('[data-switcher-item]')).toHaveLength(3)
  })

  it('leads every phone tab somewhere: Projects to its page, + to quick add in a bottom sheet (Figma 122:11990)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: { title: '', tokens: [] } }), { status: 200 })))
    setViewport(390)
    shell.value = { ...shell.value!, unread: { A: 3 } }
    const w = render()
    const tabs = w.get('.shell__tabbar')
    expect(tabs.find('[aria-disabled="true"]').exists()).toBe(false)
    expect(tabs.get('a[href="/w/alpha/projects"]').text()).toContain('Projects')
    expect(tabs.get('a[href="/w/alpha/inbox"]').text()).toContain('3')
    await tabs.get('[data-testid="tab-add"]').trigger('click')
    await nextTick()
    await nextTick()
    const sheet = document.querySelector('[role="dialog"][aria-modal="true"]')
    expect(sheet?.getAttribute('data-side')).toBe('bottom')
    expect(sheet?.querySelector('.quick__input')).not.toBeNull()
    vi.unstubAllGlobals()
  })

  it('marks Projects as the current tab inside a project', () => {
    setViewport(390)
    const w = mount(AppShell, {
      attachTo: document.body,
      props: { workspace: alpha, title: 'Launch', activeProject: 'P1' },
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    expect(w.get('.shell__tabbar a[href="/w/alpha/projects"]').attributes('aria-current')).toBe('page')
  })

  it('opens the same sheet from the workspace mark in the phone topbar', async () => {
    setViewport(390)
    const w = render()
    await w.get('[data-testid="phone-switcher"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(document.querySelector('[role="dialog"][aria-modal="true"]')?.getAttribute('data-side')).toBe('bottom')
  })

  it('renders the German and Russian labels', () => {
    expect(render(alpha, 'de').text()).toContain('Mitglieder')
    expect(render(alpha, 'ru').text()).toContain('Участники')
  })

  it('opens quick add with Q from anywhere, but not while typing', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: { title: '', tokens: [] } }), { status: 200 })))
    render()
    const input = document.body.appendChild(document.createElement('input'))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'q', code: 'KeyQ', bubbles: true, cancelable: true }))
    await nextTick()
    expect(document.querySelector('.quick__input')).toBeNull()
    press({ key: 'q', code: 'KeyQ' })
    await nextTick()
    await nextTick()
    expect(document.querySelector('.quick__input')).not.toBeNull()
    vi.unstubAllGlobals()
  })
})
