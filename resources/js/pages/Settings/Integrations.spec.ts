import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import Integrations from './Integrations.vue'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { shell: { user: { sub: 'sub-ada', name: 'Ada' }, workspaces: [{ id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }] } } }),
  Head: (await import('vue')).defineComponent({ setup: () => () => null }),
}))

/*
 * Workspace Settings · Integrations — M6.10 (Figma 161:26595 / 161:26638 / 161:26695 + dev note 2): the
 * Google Workspace card off (allowed domain validated with an inline error, Connect), waiting for the
 * Google admin (Check now, Copy admin instructions, Cancel), on (domains, Turn off), the member's
 * read-only view with their own "My Google account · Link"; the other cards' live state. The AI switch
 * lives in Settings → AI now.
 */
type GoogleState = { enabled: boolean; allowed_domains: string[]; available: boolean; status: 'off' | 'pending' | 'on'; requested_at: string | null; enabled_by: string | null; client_id: string | null }
let state: { can_manage: boolean; google_drive: GoogleState; email: { enabled: boolean; accepting: boolean }; calendar: { ready: boolean }; asana: { ready: boolean }; monday: { ready: boolean } }
let calls: [string, string, unknown][]
let refuse = false
let gate: Promise<void> | null = null // holds the GET (the reload) until released

enableAutoUnmount(afterEach)
beforeEach(async () => {
  state = {
    can_manage: true,
    google_drive: { enabled: false, allowed_domains: [], available: true, status: 'off', requested_at: null, enabled_by: null, client_id: '123.apps.googleusercontent.com' },
    email: { enabled: true, accepting: false },
    calendar: { ready: true },
    asana: { ready: true },
    monday: { ready: false },
  }
  calls = []
  refuse = false
  gate = null
  await loadNamespace('integrations')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([method, url, body])
    if (url.endsWith('/me/drive')) return new Response(JSON.stringify({ data: { enabled: true, available: true, connected: false, email: null, domain: null, connected_at: null } }))
    if (!url.includes('workspace-integrations')) return new Response(JSON.stringify({ data: [] }))
    if (url.endsWith('/check')) return new Response(JSON.stringify({ data: { status: 'pending', requested_at: state.google_drive.requested_at, enabled_by: 'Ada' } }))
    if (method === 'PATCH') {
      if (refuse) return new Response(JSON.stringify({ message: 'no' }), { status: 403 })
      const g = { ...state.google_drive, ...body }
      g.status = !g.enabled ? 'off' : g.allowed_domains.length ? 'pending' : 'on'
      g.requested_at = g.status === 'pending' ? '2026-11-30T10:14:00Z' : null
      state.google_drive = g
      return new Response(JSON.stringify({ data: { enabled: g.enabled, allowed_domains: g.allowed_domains } }))
    }
    const snapshot = JSON.parse(JSON.stringify(state))
    if (gate) await gate
    return new Response(JSON.stringify({ data: snapshot }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = (role: 'owner' | 'member' = 'owner') =>
  mount(Integrations, { props: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('workspace integrations — M6.10 Google Workspace', () => {
  it('validates the allowed domain inline and connects — then waits for the Google admin', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-integration="google_drive"]').text()).toContain('Not connected')
    expect(w.get('[data-testid="wi-google-badge"]').text()).toBe('Off')
    await w.get('input[data-testid="wi-domain-input"], [data-testid="wi-domain-input"] input').setValue('https://ventureco.hu')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(w.get('[data-testid="wi-domain-error"]').text()).toContain('no https://, no @')
    expect(calls.some(([m]) => m === 'PATCH')).toBe(false)
    await w.get('input[data-testid="wi-domain-input"], [data-testid="wi-domain-input"] input').setValue('VentureCo.hu')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(calls.find(([m]) => m === 'PATCH')?.[2]).toEqual({ enabled: true, allowed_domains: ['ventureco.hu'] })
    expect(w.get('[data-testid="wi-google-badge"]').text()).toBe('Pending')
    expect(w.get('[data-testid="wi-google-pending"]').text()).toContain('We check every 15 minutes')
    await w.get('[data-testid="wi-google-check"]').trigger('click')
    await flushPromises()
    expect(calls.some(([m, u]) => m === 'POST' && u.endsWith('/workspace-integrations/google_drive/check'))).toBe(true)
    expect(useToast().toasts.at(-1)?.title).toContain('Still waiting')
  })

  it('cancels a pending request and jumps back with an error toast on a refusal', async () => {
    state.google_drive = { ...state.google_drive, enabled: true, allowed_domains: ['ventureco.hu'], status: 'pending', requested_at: '2026-11-30T10:14:00Z' }
    const w = render()
    await flushPromises()
    refuse = true
    await w.get('[data-testid="wi-google-cancel"]').trigger('click')
    await flushPromises()
    expect(calls.find(([m]) => m === 'PATCH')?.[2]).toEqual({ enabled: false })
    expect(w.get('[data-testid="wi-google-badge"]').text()).toBe('Pending')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('keeps a domain added while the reload after Connect is still in flight', async () => {
    const w = render()
    await flushPromises()
    let release!: () => void
    gate = new Promise<void>((r) => (release = r))
    await w.get('form').trigger('submit') // any account: on at once, then a (held) reload
    await flushPromises()
    await w.get('[data-testid="wi-domain-add"]').trigger('click')
    await w.get('input[data-testid="wi-domain-add-input"], [data-testid="wi-domain-add-input"] input').setValue('ventureco.group')
    await w.get('.wi__add').trigger('submit')
    await flushPromises()
    release() // the stale snapshot (no domain) arrives last
    await flushPromises()
    expect(w.get('[data-testid="wi-domain"]').text()).toBe('@ventureco.group')
    expect(state.google_drive.allowed_domains).toEqual(['ventureco.group'])
  })

  it('is read-only for a member, with their own Google account to link', async () => {
    state.can_manage = false
    state.google_drive = { ...state.google_drive, enabled: true, allowed_domains: ['ventureco.hu'], status: 'on', enabled_by: 'Tamás', client_id: null }
    const w = render('member')
    await flushPromises()
    expect(w.get('[data-testid="wi-google-line"]').text()).toBe('Connected by Tamás · ventureco.hu')
    expect(w.get('[data-testid="wi-readonly"]').text()).toContain('Only workspace admins can change this.')
    expect(w.find('[data-testid="wi-google-off"]').exists()).toBe(false)
    expect(w.get('[data-testid="wi-google-mine"]').text()).toContain('Not linked')
  })

  it('shows the drivers\' live state and no e-mail card while e-mail to task is off', async () => {
    state.google_drive.available = false
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="wi-drive-waiting"]').text()).toBe('Waiting for Google credentials')
    expect(w.get('[data-testid="wi-email-waiting"]').text()).toBe('Waiting for ventMail inbound')
    expect(w.get('[data-integration="asana"]').text()).toContain('Ready')
    expect(w.get('[data-integration="monday"]').text()).toContain('Excel')
    expect(w.find('[data-integration="ai"]').exists()).toBe(false)
    state.email.enabled = false
    const v = render()
    await flushPromises()
    expect(v.find('[data-integration="email"]').exists()).toBe(false)
  })
})
