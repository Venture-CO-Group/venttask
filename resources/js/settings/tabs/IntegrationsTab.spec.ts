import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { maskFeedUrl, type Integrations } from '../integrations/api'
import IntegrationsTab from './IntegrationsTab.vue'

/*
 * M6.8 I1 / I2 — Settings · Integrations (Figma 136:17085 + dev notes 1–2): the feed URL masked in the
 * field and copied whole, Regenerate with an Undo toast, the include chips saved at once (and back with
 * an error toast), the e-mail address with where tasks land and "Waiting for ventMail inbound".
 */
const URL = 'https://task.ventureco.app/ics/u/9fK2abcdefghijklmnopqrstuvwxyzABCDEFGHIJQx7.ics'
const base = (): Integrations => ({
  calendar: { id: 'F1', url: URL, project_ids: [], include_description: false },
  email: { id: 'E1', address: 'k7q2mabcdefghijklmnopqrstuvwxyz2@in.task.ventureco.app', workspace_id: 'A', project_id: null },
  email_enabled: true,
  email_live: false,
  workspaces: [{ id: 'A', name: 'Alpha', projects: [{ id: 'P1', name: 'Website relaunch', color: null, can_add: true }, { id: 'P2', name: 'Read only', color: null, can_add: false }] }],
})
let state: Integrations
let calls: [string, string, unknown][]
let refuse = false
let written: string[]
let google: Record<string, unknown>

enableAutoUnmount(afterEach)
beforeEach(async () => {
  state = base()
  google = { connected: true, email: 'tamas@ventureco.group', domain: 'ventureco.group', connected_at: null, enabled: true, available: true }
  calls = []
  refuse = false
  written = []
  await loadNamespace('integrations')
  vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText: async (text: string) => void written.push(text) } })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const body = init.body ? JSON.parse(String(init.body)) : null
    const method = init.method ?? 'GET'
    calls.push([method, url, body])
    if (url.endsWith('/me/drive')) {
      if (method === 'DELETE') {
        if (refuse) return new Response(JSON.stringify({ message: 'no' }), { status: 500 })
        google = { ...google, connected: false, email: null }
        return new Response(JSON.stringify({ data: google, undo_token: 'u9' }))
      }
      return new Response(JSON.stringify({ data: google }))
    }
    if (method !== 'GET' && refuse) return new Response(JSON.stringify({ message: 'no' }), { status: 500 })
    if (method === 'PATCH' && url.endsWith('/calendar')) state.calendar = { ...state.calendar!, ...body }
    if (method === 'POST' && url.endsWith('/calendar')) {
      state.calendar = { ...state.calendar!, url: URL.replace('9fK2', 'zzzz') }
      return new Response(JSON.stringify({ data: state, undo_token: 'u1' }))
    }
    return new Response(JSON.stringify({ data: state, undo_token: null }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = () =>
  mount(IntegrationsTab, { props: { workspace: { id: 'A', slug: 'alpha', name: 'Alpha', role: 'member' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('settings · integrations — M6.8', () => {
  it('masks the feed URL like the Figma field and copies it whole', async () => {
    expect(maskFeedUrl(URL)).toBe('https://task.ventureco.app/ics/u/9fK2…Qx7.ics')
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="ics-url"]').text()).toBe('https://task.ventureco.app/ics/u/9fK2…Qx7.ics')
    expect(w.get('[data-testid="ics-url"]').text()).not.toContain('abcdefghijklmnop')
    await w.get('[data-testid="ics-copy"]').trigger('click')
    await flushPromises()
    expect(written).toEqual([URL])
  })

  it('regenerates after a confirm (M6.10, Figma 161:26408), with an Undo toast', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="ics-regenerate"]').trigger('click')
    await flushPromises()
    expect(calls.some(([m]) => m === 'POST')).toBe(false)
    ;(document.querySelector('[data-testid="ics-confirm-yes"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(calls.find(([m]) => m === 'POST')![1]).toBe('/api/v1/w/alpha/me/integrations/calendar')
    expect(useToast().toasts.at(-1)?.title).toBe('New feed link — the old one stopped working')
    expect(w.get('[data-testid="ics-url"]').text()).toContain('zzzz')
  })

  it('saves Descriptions at once and jumps back with an error toast on a refusal', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="ics-descriptions"]').trigger('click')
    await flushPromises()
    expect(calls.find(([m]) => m === 'PATCH')![2]).toEqual({ include_description: true })
    refuse = true
    await w.get('[data-testid="ics-descriptions"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="ics-descriptions"]').attributes('aria-pressed')).toBe('true')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('lists my private tasks and projects I may add to as targets, and says ventMail is not live yet', async () => {
    const w = render()
    await flushPromises()
    const options = w.findAll('select[data-testid="email-target"] option').map((o) => o.text())
    expect(options).toContain('My tasks (private)')
    expect(options).toContain('Website relaunch')
    expect(options).not.toContain('Read only')
    expect(w.get('[data-testid="email-waiting"]').text()).toBe('Waiting for ventMail inbound')
    await w.get('select[data-testid="email-target"]').setValue('A:P1')
    await flushPromises()
    expect(calls.find(([m, u]) => m === 'PATCH' && u.endsWith('/email'))![2]).toEqual({ workspace_id: 'A', project_id: 'P1' })
  })

  it('shows no e-mail card at all while e-mail to task is switched off (backlog M7, owner 2026-11-30)', async () => {
    state.email_enabled = false
    state.email = null
    const w = render()
    await flushPromises()
    expect(w.find('[data-integration="calendar"]').exists()).toBe(true)
    expect(w.find('[data-integration="email"]').exists()).toBe(false)
    expect(w.find('[data-testid="email-create"]').exists()).toBe(false)
    expect(w.text()).not.toContain('ventMail')
  })

  it('offers to create the feed and the address when there are none', async () => {
    state.calendar = null
    state.email = null
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="ics-create"]').exists()).toBe(true)
    expect(w.find('[data-testid="email-create"]').exists()).toBe(true)
  })

  it('shows my Google account and disconnects it at once with an Undo (G1, dev note 3)', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="google-connected"]').text()).toBe('Connected · tamas@ventureco.group')
    await w.get('[data-testid="google-disconnect"]').trigger('click')
    await flushPromises()
    expect(calls.some(([m, u]) => m === 'DELETE' && u.endsWith('/me/drive'))).toBe(true)
    expect(w.find('[data-testid="google-not-connected"]').exists()).toBe(true)
    expect(useToast().toasts.at(-1)?.title).toBe('Google account disconnected — linked items stay as links')
  })

  it('jumps back when the disconnect is refused, and says when Google is not set up', async () => {
    const w = render()
    await flushPromises()
    refuse = true
    await w.get('[data-testid="google-disconnect"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="google-connected"]').exists()).toBe(true)
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
    google = { ...google, connected: false, available: false }
    const v = render()
    await flushPromises()
    expect(v.get('[data-testid="google-waiting"]').text()).toBe('Waiting for Google credentials')
  })
})
