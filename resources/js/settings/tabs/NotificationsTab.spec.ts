import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import NotificationsTab from './NotificationsTab.vue'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { shell: { projects: [{ id: 'P1', name: 'Launch', color: null, open: 0 }] }, preferences: { timezone: 'Europe/Budapest' } } }),
}))

/*
 * Settings · Notifications — M6.10 (Figma 160:26327 + dev notes): the matrix of the code's twelve
 * events × Inbox (always on) / Browser / Digest, quiet hours and working days, the summary e-mail
 * (off / daily / weekly, 30-minute times, weekday only for weekly) and "More" — saved at once, back
 * with an error toast on a refusal.
 */
const on = (push: boolean, digest = false) => ({ app: true, email: false, digest, push })
const settings = {
  events: { assigned: on(true, true), mentioned: on(true, true), commented: on(false, true), followed: on(false), due: on(true, true), invited: on(false), files: on(true), import: on(false), approvals: on(true, true), reminders: on(true), status: on(false, true), messages: on(false, true) },
  digest: { enabled: true, time: '08:00', days: [1, 2, 3, 4, 5], frequency: 'daily', weekday: null },
  quiet: { enabled: true, from: '20:00', to: '07:00' },
  workdays: [1, 2, 3, 4, 5],
  reminders: { day_before: false, on_due: false },
  more: { follow_own_projects: true, own_actions: false },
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
    if (url.endsWith('/test-digest')) return new Response(JSON.stringify({ data: { sent: true } }), { status: 202 })
    return new Response(JSON.stringify({ data: init.method === 'PUT' ? { ...settings, ...body, events: { ...settings.events, ...(body.events ?? {}) } } : settings }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = () => mount(NotificationsTab, { props: { workspace: { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('settings · notifications — M6.10', () => {
  it('shows the twelve events in two groups × Inbox (locked on), E-mail (kept, H67), Browser and Digest', async () => {
    const w = render()
    await flushPromises()
    const head = w.get('[data-testid="notification-matrix"] thead').text()
    expect(head).toContain('Inbox')
    expect(head).toContain('Email')
    expect(head).toContain('Browser')
    expect(head).toContain('Digest')
    expect(w.get('[data-testid="notification-matrix"]').text()).toContain('About my tasks')
    expect(w.findAll('[data-testid="notification-matrix"] tbody tr').length).toBe(14)
    const inbox = w.get('[data-testid="notify-followed-app"] input').element as HTMLInputElement
    expect(inbox.checked).toBe(true)
    expect(inbox.disabled).toBe(true)
    await w.get('[data-testid="notify-commented-push"] input').setValue(true)
    await flushPromises()
    expect(calls.find(([m]) => m === 'PUT')![2]).toEqual({ events: { commented: { push: true } } })
    await w.get('[data-testid="notify-followed-digest"] input').setValue(true)
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ events: { followed: { digest: true } } })
    await w.get('[data-testid="notify-commented-email"] input').setValue(true)
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ events: { commented: { email: true } } })
  })

  it('saves the working days, and the weekly summary with its weekday (only shown for weekly)', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="workday-6"]').trigger('click')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ workdays: [1, 2, 3, 4, 5, 6] })
    expect(w.find('[data-testid="summary-weekday"]').exists()).toBe(false)
    await w.get('[data-testid="summary-weekly"]').trigger('click')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ digest: { ...settings.digest, enabled: true, frequency: 'weekly' } })
    expect(w.find('[data-testid="summary-weekday"]').exists()).toBe(true)
  })

  it('hides the quiet-hour controls while quiet hours are off', async () => {
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="quiet-from"]').exists()).toBe(true)
    await w.get('[data-testid="quiet-toggle"] button').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="quiet-from"]').exists()).toBe(false)
    expect(w.find('[data-testid="workday-1"]').exists()).toBe(false)
  })

  it('saves "More" at once and jumps back with an error toast on a refusal', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="more-own"] button').trigger('click')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT').at(-1)![2]).toEqual({ more: { own_actions: true } })
    refuse = true
    await w.get('[data-testid="workday-1"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="workday-1"]').attributes('aria-pressed')).toBe('true')
    expect(useToast().toasts.some((x) => x.variant === 'error')).toBe(true)
  })

  it('sends a digest preview as the test when this browser takes no notifications', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="more-test"]').trigger('click')
    await flushPromises()
    expect(calls.some(([m, u]) => m === 'POST' && u === '/api/v1/me/notification-settings/test-digest')).toBe(true)
  })

  it('tells when this browser cannot take notifications', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="push-card"]').attributes('data-state')).toBe('unsupported')
    expect(w.get('[data-testid="push-card"]').text()).toContain('Not supported in this browser')
  })
})
