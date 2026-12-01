import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { safeDriveHref, type DriveLink, type DriveMeta } from './drive/api'
import DriveLinks from './DriveLinks.vue'

/*
 * M6.8 G1 — Drive links on a task (Figma 146:24601 + dev notes 1–2): rows open on Google in a new tab
 * (only Drive's own https hosts), local glyphs, plain links when Drive is off; remove is optimistic
 * with an Undo and jumps back on a refusal; pick() connects first, then the (mocked) Google Picker
 * hands ids to the server, which answers what Google says.
 */
const link = (over: Partial<DriveLink> = {}): DriveLink => ({
  id: 'L1', provider: 'google', kind: 'folder', name: 'Hero photos', mime: 'application/vnd.google-apps.folder',
  web_view_link: 'https://drive.google.com/drive/folders/1AbC', linked_by: { sub: 's1', name: 'Tamás' }, created_at: '2026-11-30T10:00:00Z', can: { remove: true }, ...over,
})
const on: DriveMeta = { enabled: true, available: true, connected: true }
let calls: [string, string, unknown][]
let answers: Record<string, () => Response>

enableAutoUnmount(afterEach)
beforeEach(async () => {
  calls = []
  answers = {}
  await loadNamespace('integrations')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push([method, url, init.body ? JSON.parse(String(init.body)) : null])
    const key = `${method} ${url.replace(/^.*\/api\/v1\/w\/alpha/, '')}`
    return answers[key]?.() ?? new Response(JSON.stringify({ undo_token: 'u1' }))
  }))
  useToast().clear()
})
afterEach(() => {
  vi.unstubAllGlobals()
  delete window.google
  delete window.gapi
})

const render = (links: DriveLink[], meta: DriveMeta = on) =>
  mount(DriveLinks, { props: { slug: 'alpha', taskId: 'T1', links, meta, locale: 'en' }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('drive links — M6.8 G1', () => {
  it('renders a folder and a Docs file with local glyphs and new-tab links on Drive\'s hosts only', async () => {
    const w = render([link(), link({ id: 'L2', kind: 'file', name: 'Copy deck v4', mime: 'application/vnd.google-apps.document', web_view_link: 'https://docs.google.com/document/d/1x/edit', linked_by: { sub: 's2', name: 'Anna' } })])
    await flushPromises()
    const rows = w.findAll('[data-testid="drive-link"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Google Drive folder · linked by Tamás')
    expect(rows[1].text()).toContain('Google Docs · linked by Anna')
    const a = rows[0].get('a')
    expect(a.attributes('href')).toBe('https://drive.google.com/drive/folders/1AbC')
    expect(a.attributes('target')).toBe('_blank')
    expect(a.attributes('rel')).toContain('noopener')
    expect(w.find('img').exists()).toBe(false)
  })

  it('never renders a link off Drive\'s https hosts', async () => {
    for (const bad of ['javascript:alert(1)', 'http://drive.google.com/x', 'https://drive.google.com.evil.example/', 'https://u@docs.google.com/x', 'https://docs.google.com:444/x']) expect(safeDriveHref(bad)).toBeNull()
    const w = render([link({ web_view_link: 'javascript:alert(1)' })])
    await flushPromises()
    expect(w.find('a').exists()).toBe(false)
    expect(w.text()).toContain('Hero photos')
  })

  it('shows plain links when Drive is turned off for the workspace (M6.10, Figma 161:26568)', async () => {
    const w = render([link()], { enabled: false, available: true, connected: false })
    await flushPromises()
    expect(w.text()).toContain('Plain link · preview unavailable')
    expect(w.get('.dl__name').text()).toMatch(/^drive\.google\.com\//)
    expect(w.find('[data-testid="drive-link-menu"]').exists()).toBe(false)
  })

  it('removes at once with an Undo, and jumps back with an error toast on a refusal', async () => {
    const w = render([link()])
    await flushPromises()
    await w.get('[data-testid="drive-link-menu"]').trigger('click')
    // The shared context menu is mounted by the shell; call through it as the user would.
    const { useContextMenu } = await import('@/composables/useContextMenu')
    const menu = useContextMenu()
    expect(menu.state.items.map((i) => i.key)).toEqual(['remove'])
    menu.state.onSelect?.(menu.state.items[0])
    await flushPromises()
    expect(w.findAll('[data-testid="drive-link"]')).toHaveLength(0)
    expect(calls.some(([m, u]) => m === 'DELETE' && u.endsWith('/drive-links/L1'))).toBe(true)
    expect(useToast().toasts.some((t) => t.variant === 'undo' || String(t.title).includes('Link removed'))).toBe(true)

    answers['DELETE /drive-links/L1'] = () => new Response(JSON.stringify({ message: 'no' }), { status: 500 })
    await w.setProps({ links: [link()] })
    await w.get('[data-testid="drive-link-menu"]').trigger('click')
    menu.state.onSelect?.(menu.state.items[0])
    await flushPromises()
    expect(w.findAll('[data-testid="drive-link"]')).toHaveLength(1)
    expect(useToast().toasts.some((t) => t.variant === 'error')).toBe(true)
  })

  it('sends the person to Google to connect first, back to this page', async () => {
    answers['POST /me/drive/picker'] = () => new Response(JSON.stringify({ message: 'connect', code: 'drive_not_connected' }), { status: 409 })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, pathname: '/w/alpha/p/P1', search: '?task=T1', href: 'https://x/w/alpha/p/P1?task=T1', assign })
    const w = render([])
    await flushPromises()
    await (w.vm as unknown as { pick: () => Promise<void> }).pick()
    expect(assign).toHaveBeenCalledWith('/w/alpha/integrations/google/connect?return=%2Fw%2Falpha%2Fp%2FP1%3Ftask%3DT1')
  })

  it('opens the (mocked) Google Picker with the token, links only the picked ids, and says how many', async () => {
    answers['POST /me/drive/picker'] = () => new Response(JSON.stringify({ data: { access_token: 'at', expires_at: '', client_id: 'c', api_key: 'k', app_id: '123', max_items: 20 } }))
    answers['POST /tasks/T1/drive-links'] = () => new Response(JSON.stringify({ data: [link(), link({ id: 'L2', name: 'Copy deck v4', kind: 'file', mime: 'application/vnd.google-apps.document' })] }), { status: 201 })
    const seen: Record<string, unknown> = {}
    class Builder {
      addView() { return this }
      enableFeature() { return this }
      setMaxItems(n: number) { seen.max = n; return this }
      setOAuthToken(tok: string) { seen.token = tok; return this }
      setDeveloperKey(k: string) { seen.key = k; return this }
      setAppId(id: string) { seen.app = id; return this }
      setLocale() { return this }
      setCallback(cb: (d: unknown) => void) { seen.cb = cb; return this }
      build() { return { setVisible: () => (seen.cb as (d: unknown) => void)({ action: 'picked', docs: [{ id: '1AbC' }, { id: '1Doc' }] }) } }
    }
    window.google = { picker: { Action: { PICKED: 'picked', CANCEL: 'cancel' }, Feature: { MULTISELECT_ENABLED: 'multi' }, ViewId: { DOCS: 'docs' }, DocsView: class { setIncludeFolders() { return this } setSelectFolderEnabled() { return this } }, PickerBuilder: Builder } as never }
    const w = render([])
    await flushPromises()
    await (w.vm as unknown as { pick: () => Promise<void> }).pick()
    await flushPromises()
    expect(seen).toMatchObject({ token: 'at', key: 'k', app: '123', max: 20 })
    expect(calls.find(([m, u]) => m === 'POST' && u.endsWith('/drive-links'))?.[2]).toEqual({ ids: ['1AbC', '1Doc'] })
    expect(w.findAll('[data-testid="drive-link"]')).toHaveLength(2)
    expect(useToast().toasts.some((t) => String(t.title).includes('2 items linked'))).toBe(true)
  })

  it('says plainly when Drive is not set up on this server (no picker, no request)', async () => {
    const w = render([], { enabled: true, available: false, connected: false })
    await flushPromises()
    await (w.vm as unknown as { pick: () => Promise<void> }).pick()
    expect(calls.filter(([m]) => m === 'POST')).toHaveLength(0)
    expect(useToast().toasts.some((t) => t.variant === 'warning')).toBe(true)
  })
})
