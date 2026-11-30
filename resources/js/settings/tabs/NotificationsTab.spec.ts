import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import NotificationsTab from './NotificationsTab.vue'

/*
 * M6.7 Settings · Notifications (Figma 136:16693 + dev notes): Inbox / E-mail / Browser per event, the
 * Inbox fixed on for mentions and assignments, work days, the summary e-mail off / daily / weekly —
 * saved at once, back with an error toast on a refusal.
 */
const on = (email: boolean, push = false) => ({ app: true, email, digest: false, push })
const settings = {
  events: { assigned: on(true, true), mentioned: on(true, true), commented: on(true), followed: on(false), due: on(false), invited: on(true), files: on(true), import: on(true), approvals: on(true, true), reminders: on(false, true), status: on(true), messages: on(true) },
  digest: { enabled: true, time: '08:00', days: [1, 2, 3, 4, 5], frequency: 'daily' },
  quiet: { enabled: true, from: '20:00', to: '07:00' },
  workdays: [1, 2, 3, 4, 5],
  reminders: { day_before: false, on_due: false },
}
let calls: [string, string, unknown][]
let refuse = false

enableAutoUnmount(afterEach)
beforeEach(async () => {
  calls = []
  refuse = false
  await loadNamespace('notifsettings')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([init.method ?? 'GET', url, body])
    if (url === '/api/v1/me/push') return new Response(JSON.stringify({ data: { available: false, public_key: null, devices: 0 } }))
    if (init.method === 'PUT' && refuse) return new Response(JSON.stringify({ message: 'no' }), { status: 500 })
    return new Response(JSON.stringify({ data: init.method === 'PUT' ? { ...settings, ...body, events: { ...settings.events, ...(body.events ?? {}) } } : settings }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = () => mount(NotificationsTab, { props: { workspace: { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('settings · notifications — M6.7', () => {
  it('shows Inbox, E-mail and Browser per event, the Inbox fixed on for mentions', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="notification-matrix"] thead').text()).toContain('Browser')
    const inbox = w.get('[data-testid="notify-mentioned-app"]').element as HTMLInputElement
    expect(inbox.checked).toBe(true)
    expect(inbox.disabled).toBe(true)
    await w.get('[data-testid="notify-commented-push"]').setValue(true)
    await flushPromises()
    expect(calls.find(([m]) => m === 'PUT')![2]).toEqual({ events: { commented: { ...on(true), push: true } } })
  })

  it('saves the work days and the weekly summary, named by its first work day', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="workday-6"]').trigger('click')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ workdays: [1, 2, 3, 4, 5, 6] })
    expect(w.get('[data-testid="summary-choice"]').text()).toContain('Weekly · Monday 08:00')
    const weekly = w.findAll('[data-testid="summary-choice"] button').find((b) => b.text().startsWith('Weekly'))!
    await weekly.trigger('click')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ digest: { ...settings.digest, enabled: true, frequency: 'weekly' } })
  })

  it('never saves an empty week, and jumps back with an error toast on a refusal', async () => {
    const w = render()
    await flushPromises()
    refuse = true
    await w.get('[data-testid="workday-1"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="workday-1"]').attributes('aria-pressed')).toBe('true')
    expect(useToast().toasts.some((x) => x.variant === 'error')).toBe(true)
  })

  it('tells when this browser cannot take notifications', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="push-card"]').attributes('data-state')).toBe('unsupported')
    expect(w.get('[data-testid="push-card"]').text()).toContain('Not supported in this browser')
  })
})
