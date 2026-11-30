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
 * M6.8 G1 — workspace Settings · Integrations (Figma 146:24278 + dev notes 1, 3): the Drive switch and
 * the allowed domains saved at once (and back with an error toast on a refusal), a malformed domain
 * refused before it leaves the page, members read-only, "Waiting for …" while a driver is Null.
 */
let state: { can_manage: boolean; google_drive: { enabled: boolean; allowed_domains: string[]; available: boolean }; ai: { enabled: boolean; available: boolean; used: number; quota: number }; email: { enabled: boolean; accepting: boolean }; calendar: { ready: boolean }; asana: { ready: boolean } }
let calls: [string, string, unknown][]
let refuse = false

enableAutoUnmount(afterEach)
beforeEach(async () => {
  state = { can_manage: true, google_drive: { enabled: true, allowed_domains: ['ventureco.group'], available: false }, ai: { enabled: false, available: true, used: 1284, quota: 5000 }, email: { enabled: true, accepting: false }, calendar: { ready: true }, asana: { ready: true } }
  calls = []
  refuse = false
  await loadNamespace('integrations')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([method, url, body])
    if (!url.includes('workspace-integrations')) return new Response(JSON.stringify({ data: [] }))
    if (method === 'PATCH') {
      if (refuse) return new Response(JSON.stringify({ message: 'no' }), { status: 403 })
      if (url.endsWith('/ai')) {
        state.ai = { ...state.ai, ...body }
        return new Response(JSON.stringify({ data: { enabled: state.ai.enabled, allowed_domains: [] } }))
      }
      state.google_drive = { ...state.google_drive, ...body }
      return new Response(JSON.stringify({ data: { enabled: state.google_drive.enabled, allowed_domains: state.google_drive.allowed_domains } }))
    }
    return new Response(JSON.stringify({ data: state }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = (role: 'owner' | 'member' = 'owner') =>
  mount(Integrations, { props: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('workspace integrations — M6.8 G1', () => {
  it('shows the Drive switch, the domains and the drivers\' live state', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-integration="google_drive"]').text()).toContain('Google Drive')
    expect(w.get('[data-testid="wi-drive-waiting"]').text()).toBe('Waiting for Google credentials')
    expect(w.get('[data-testid="wi-domain"]').text()).toBe('@ventureco.group')
    expect(w.get('[data-testid="wi-email-waiting"]').text()).toBe('Waiting for ventMail inbound')
    expect(w.get('[data-integration="asana"]').text()).toContain('Ready')
  })

  it('shows no e-mail card while e-mail to task is switched off (backlog M7, owner 2026-11-30)', async () => {
    state.email.enabled = false
    const w = render()
    await flushPromises()
    expect(w.find('[data-integration="email"]').exists()).toBe(false)
    expect(w.find('[data-testid="wi-email-waiting"]').exists()).toBe(false)
    expect(w.find('[data-integration="calendar"]').exists()).toBe(true)
  })

  it('turns Drive off at once and back on a refusal with an error toast', async () => {
    const w = render()
    await flushPromises()
    refuse = true
    await w.get('[data-testid="wi-drive-toggle"] [role="switch"]').trigger('click')
    await flushPromises()
    expect(calls.find(([m]) => m === 'PATCH')?.[2]).toEqual({ enabled: false })
    expect(w.get('[data-testid="wi-drive-toggle"] [role="switch"]').attributes('aria-checked')).toBe('true')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('adds a domain (the @ and capitals dropped), refuses a malformed one, removes one', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="wi-domain-add"]').trigger('click')
    await w.get('[data-testid="wi-domain-input"]').setValue('not a domain')
    await w.get('form').trigger('submit')
    expect(w.find('[role="alert"]').exists()).toBe(true)
    expect(calls.filter(([m]) => m === 'PATCH')).toHaveLength(0)
    await w.get('[data-testid="wi-domain-input"]').setValue('@Civilut.HU')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(calls.at(-1)?.[2]).toEqual({ allowed_domains: ['ventureco.group', 'civilut.hu'] })
    expect(w.findAll('[data-testid="wi-domain"]').map((c) => c.text())).toEqual(['@ventureco.group', '@civilut.hu'])
  })

  it('is read-only for a member', async () => {
    state.can_manage = false
    const w = render('member')
    await flushPromises()
    expect(w.find('[data-testid="wi-readonly"]').exists()).toBe(true)
    expect(w.get('[data-testid="wi-drive-toggle"] [role="switch"]').attributes()).toHaveProperty('disabled')
    expect(w.find('[data-testid="wi-domain-add"]').exists()).toBe(false)
  })

  // M6.9 (dev note 2): the Claude AI switch with the month's requests against the quota.
  it('turns the AI assistant on at once, shows the usage, and jumps back on a refusal', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-integration="ai"]').text()).toContain('Claude AI assistant')
    expect(w.get('[data-testid="wi-ai-usage"]').text()).toBe('1,284 / 5,000 requests this month')
    await w.get('[data-testid="wi-ai-toggle"] [role="switch"]').trigger('click')
    await flushPromises()
    expect(calls.at(-1)).toEqual(['PATCH', '/api/v1/w/alpha/workspace-integrations/ai', { enabled: true }])
    expect(w.get('[data-testid="wi-ai-toggle"] [role="switch"]').attributes('aria-checked')).toBe('true')
    refuse = true
    await w.get('[data-testid="wi-ai-toggle"] [role="switch"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="wi-ai-toggle"] [role="switch"]').attributes('aria-checked')).toBe('true')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('says it waits for the Claude API key while the Null driver is on (H44)', async () => {
    state.ai.available = false
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="wi-ai-waiting"]').text()).toBe('Waiting for the Claude API key')
  })
})
