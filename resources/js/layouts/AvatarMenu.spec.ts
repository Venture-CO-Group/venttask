import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, type I18n } from '@/i18n'
import { appearance, applyAppearance, DEFAULT_APPEARANCE } from '@/settings/appearance'
import { settingsModal } from '@/settings/modal'
import type { ShellProps, WorkspaceItem } from '@/shell'

/*
 * M6.1 avatar menu (Figma 129:12433): header with name, e-mail and the out-of-office badge; Set out of
 * office, Profile & settings (⌘,), Language and Theme submenus, Keyboard shortcuts, ventSSO, Sign out.
 * The language switches in place (no reload); the theme shows at once, persists, and jumps back if refused.
 */
const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }))
const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    router: { post, visit: vi.fn(), on: () => () => {} },
    Link: vue.defineComponent({
      props: { href: { type: String, required: true } },
      setup: (props, { slots, attrs }) => () => vue.h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
  }
})

const AppShell = (await import('./AppShell.vue')).default
const alpha: WorkspaceItem = { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' }
let i18n: I18n
let calls: [string, string, unknown][]
let fail = false

function render() {
  i18n = createI18n('en')
  return mount(AppShell, {
    attachTo: document.body,
    props: { workspace: alpha, title: 'My Day', active: 'myDay' },
    slots: { default: () => h('p', 'content') },
    global: { provide: { [I18N_KEY as symbol]: i18n } },
  })
}
const menu = () => document.querySelector<HTMLElement>('[data-testid="context-menu"]')
const item = (id: string) => document.querySelector<HTMLElement>(`[data-testid="${id}"]`)

enableAutoUnmount(afterEach)

beforeEach(() => {
  vi.spyOn(navigator, 'platform', 'get').mockReturnValue('MacIntel')
  window.matchMedia = ((q: string) => ({ matches: q.includes('min-width: 1024') || q.includes('prefers-color-scheme: light'), addEventListener: () => {}, removeEventListener: () => {} })) as unknown as typeof window.matchMedia
  const shell: ShellProps = { user: { sub: 'sub-ada', name: 'Ada Lovelace', email: 'ada@example.test', away: { until: '2027-01-04', message: null, delegate: null } }, workspaces: [alpha] }
  page.props = reactive({ shell, locale: 'en', ssoBase: 'https://sso.example', preferences: { weekStart: null, timezone: 'UTC', ...DEFAULT_APPEARANCE } })
  applyAppearance({ ...DEFAULT_APPEARANCE })
  calls = []
  fail = false
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url, init.body ? JSON.parse(String(init.body)) : null])
    if (fail) return new Response(JSON.stringify({ message: 'no', code: 'x' }), { status: 500 })
    return new Response(JSON.stringify({ data: {} }), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }))
  useToast().clear()
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  settingsModal.open = false
  document.body.innerHTML = ''
})

describe('avatar menu — M6.1', () => {
  it('opens from the avatar with my name, e-mail and the out-of-office badge, and every item of the design', async () => {
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    expect(menu()?.textContent).toContain('Ada Lovelace')
    expect(menu()?.textContent).toContain('ada@example.test')
    expect(item('context-menu-badge')?.textContent).toContain('Out until Jan 4')
    for (const id of ['menu-ooo', 'menu-settings', 'menu-language', 'menu-theme', 'menu-shortcuts', 'menu-sso', 'menu-signout']) expect(item(id), id).not.toBeNull()
    expect(item('menu-settings')?.getAttribute('aria-keyshortcuts')).toBe('⌘,')
    expect(item('menu-language')?.textContent).toContain('English')
  })

  it('opens the same menu from the sidebar user row', async () => {
    const w = render()
    await w.get('[data-testid="sidebar-user"]').trigger('click')
    await nextTick()
    expect(item('menu-signout')).not.toBeNull()
  })

  it('marks my avatar while I am out of office', () => {
    expect(render().get('[data-testid="avatar-button"]').classes()).toContain('is-away')
  })

  it('switches the language from the menu without a reload, and saves it', async () => {
    const reload = vi.fn()
    vi.stubGlobal('location', { ...window.location, reload })
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    item('menu-language')!.click()
    await nextTick()
    item('menu-language-de')!.click()
    await flushPromises()
    expect(i18n.locale.value).toBe('de')
    expect(calls).toContainEqual(['PATCH', '/me/profile', { locale: 'de' }])
    expect(reload).not.toHaveBeenCalled()
  })

  it('sends me to ventSSO for the language when it comes from there (M6.13, H42)', async () => {
    const open = vi.fn()
    vi.stubGlobal('open', open)
    ;(page.props.preferences as Record<string, unknown>).sso = { locale: true, timezone: false }
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    item('menu-language')!.click()
    await flushPromises()
    expect(item('menu-language-de')).toBeNull()
    expect(open).toHaveBeenCalledWith(expect.stringContaining('https://sso.example/account/profile?return_to='), '_blank', 'noopener')
    expect(calls).toEqual([])
  })

  it('puts the language back with an error toast when saving fails', async () => {
    fail = true
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    item('menu-language')!.click()
    await nextTick()
    item('menu-language-hu')!.click()
    await flushPromises()
    expect(i18n.locale.value).toBe('en')
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error' })
  })

  it('offers Dark, Light and System (H43), and saves the choice', async () => {
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    item('menu-theme')!.click()
    await nextTick()
    expect(item('menu-theme-light')).not.toBeNull()
    item('menu-theme-system')!.click()
    await flushPromises()
    expect(appearance.theme).toBe('system')
    expect(calls).toContainEqual(['PATCH', '/api/v1/me/preferences', { theme: 'system' }])
  })

  it('opens the settings modal on its tab from the menu and with ⌘,', async () => {
    const w = render()
    await w.get('[data-testid="avatar-button"]').trigger('click')
    await nextTick()
    item('menu-ooo')!.click()
    await nextTick()
    expect(settingsModal).toMatchObject({ open: true, tab: 'out-of-office' })
    expect(window.location.pathname).toBe('/w/alpha/settings/out-of-office')
    settingsModal.open = false
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: ',', metaKey: true, bubbles: true, cancelable: true }))
    await nextTick()
    expect(settingsModal).toMatchObject({ open: true, tab: 'profile' })
    w.unmount()
  })
})
