import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { HttpError } from '@/http'
import Webhooks from '@/pages/Settings/Webhooks.vue'
import type { WebhookEndpoint } from './api'
import { deliveryBadge, eventsLabel, fieldErrors, reason, urlLabel } from './format'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { shell: { user: { sub: 'sub-ada', name: 'Ada' }, workspaces: [{ id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }] }, preferences: { timezone: 'Europe/Budapest' } } }),
  Head: (await import('vue')).defineComponent({ setup: () => () => null }),
}))

/*
 * M7.7 Settings · Webhooks (Figma 167:26626, dev notes 1–5): list with status and last delivery, empty
 * and error states, add with inline 422 for a refused URL, the secret shown once (eye + Copy), delete
 * optimistic with Undo and rollback, the auto-disabled card with Re-enable, the delivery log's Retry.
 */
const TASKS = ['task.created', 'task.updated', 'task.completed', 'task.deleted']
const endpoint = (over: Partial<WebhookEndpoint> = {}): WebhookEndpoint => ({
  id: '01JE7K0000000000000000000A', url: 'https://hooks.example.com/hooks/catch/123/abc', events: ['task.created', 'task.updated', 'comment.created'],
  project: null, status: 'active', active: true, disabled_reason: null, disabled_at: null, failing_since: null,
  secret_prefix: 'vtwh_3f9aXyZ', previous_secret_until: null, created_by: { sub: 'sub-ada', name: 'Ada' },
  last_delivery: { status: 'succeeded', response_code: 200, attempts: 1, error_code: null, at: new Date(Date.now() - 120000).toISOString() },
  version: 1, created_at: '2026-12-01T10:00:00Z', ...over,
})
let endpoints: WebhookEndpoint[]
let calls: [string, string, unknown][]
let answer: (method: string, url: string, body: unknown) => Response | null

enableAutoUnmount(afterEach)
beforeEach(async () => {
  endpoints = [endpoint()]
  calls = []
  answer = () => null
  await loadNamespace('webhooks')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([method, url, body])
    const custom = answer(method, url, body)
    if (custom) return custom
    if (url.includes('/projects')) return new Response(JSON.stringify({ data: [{ id: '01JP', name: 'Website relaunch' }], next_cursor: null }))
    if (url.includes('/deliveries')) {
      return new Response(JSON.stringify({ data: { items: [{ id: '01JD', delivery_id: 'dlv_01JD', event_type: 'task.updated', status: 'retrying', attempts: 3, max_attempts: 8, response_code: 500, duration_ms: 811, error_code: 'http_500', next_attempt_at: new Date(Date.now() + 720000).toISOString(), last_attempt_at: new Date().toISOString(), created_at: new Date().toISOString(), payload_kept: true }], failed: 1, next_cursor: null } }))
    }
    if (method === 'GET') return new Response(JSON.stringify({ data: { endpoints, events: { tasks: TASKS, comments: ['comment.created'], projects: ['project.created', 'project.updated', 'member.joined'] }, entitled: true, available: true, max_endpoints: 20 } }))
    return new Response(JSON.stringify({ data: {} }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = () => mount(Webhooks, { props: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } }, attachTo: document.body })
const t = (key: string, params?: Record<string, string | number | Date>) => createI18n('en').t(key, params)

describe('format — M7.7', () => {
  it('shows host and path, eliding a long path, never the query', () => {
    expect(urlLabel('https://hooks.example.com/hooks/catch/123/abc?token=x')).toBe('hooks.example.com/…/abc')
    expect(urlLabel('https://api.acme.io:8443/ventTask')).toBe('api.acme.io:8443/ventTask')
  })

  it('names task.* when exactly the task events are on, otherwise counts them', () => {
    expect(eventsLabel(endpoint({ events: TASKS as WebhookEndpoint['events'] }), TASKS, t)).toBe('task.* (4)')
    expect(eventsLabel(endpoint(), TASKS, t)).toBe('3 events')
  })

  it('reads the server\'s 422 into one translation key per field', () => {
    expect(fieldErrors(new HttpError(422, 'webhook_url_rejected', { errors: { url: ['webhooks.errors.url_private'] } }))).toEqual({ url: 'webhooks.errors.url_private' })
    expect(fieldErrors(new HttpError(422, 'validation_failed', { errors: { 'events.0': ['The selected events.0 is invalid.'] } }))).toEqual({ events: 'webhooks.errors.events_required' })
    expect(fieldErrors(new HttpError(500, null))).toEqual({})
  })

  it('explains a failure and labels a delivery', () => {
    expect(reason('http_503', t)).toBe('The endpoint answered 503.')
    expect(reason('timeout', t)).toBe('No answer within 5 seconds.')
    expect(deliveryBadge({ status: 'retrying', response_code: null, error_code: 'timeout', attempts: 2 } as never, t)).toEqual({ label: 'Timeout', tone: 'warning' })
  })
})

describe('Settings · Webhooks — M7.7', () => {
  it('lists the endpoint with its events, project, status and last delivery', async () => {
    const w = render()
    await flushPromises()
    const row = w.get('[data-testid="webhook-row-01JE7K0000000000000000000A"]')
    expect(row.text()).toContain('hooks.example.com/…/abc')
    expect(row.text()).toContain('3 events')
    expect(row.text()).toContain('All projects')
    expect(w.get('[data-testid="webhook-status-01JE7K0000000000000000000A"]').text()).toBe('Active')
    expect(row.text()).toContain('200 ·')
  })

  it('shows the empty state with Add endpoint', async () => {
    endpoints = []
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="webhooks-empty"]').text()).toContain('No endpoints yet')
    expect(w.find('[data-testid="webhook-add"]').exists()).toBe(true)
  })

  it('adds an endpoint: a refused URL shows inline, then the secret is shown once with an eye', async () => {
    endpoints = []
    let refused = true
    answer = (method, url) => {
      if (method !== 'POST' || !url.endsWith('/webhooks')) return null
      if (refused) {
        refused = false
        return new Response(JSON.stringify({ message: 'no', code: 'webhook_url_rejected', errors: { url: ['webhooks.errors.url_private'] } }), { status: 422 })
      }
      return new Response(JSON.stringify({ data: { ...endpoint({ url: 'https://ok.example.com/in' }), secret: 'vtwh_SECRETSECRETSECRET' } }), { status: 201 })
    }
    const w = render()
    await flushPromises()
    await w.get('[data-testid="webhook-add"]').trigger('click')
    await flushPromises()
    const input = document.querySelector<HTMLInputElement>('[data-testid="webhook-url"] input, input[data-testid="webhook-url"]')!
    input.value = 'https://inside.example.com/in'
    input.dispatchEvent(new Event('input'))
    document.querySelector<HTMLFormElement>('[data-testid="webhook-dialog"]')!.dispatchEvent(new Event('submit'))
    await flushPromises()
    expect(document.body.textContent).toContain('This address leads to a local, private or metadata network')
    expect(document.body.textContent).toContain('Same check runs again at every delivery')

    input.value = 'https://ok.example.com/in'
    input.dispatchEvent(new Event('input'))
    document.querySelector<HTMLFormElement>('[data-testid="webhook-dialog"]')!.dispatchEvent(new Event('submit'))
    await flushPromises()
    const post = calls.filter(([m]) => m === 'POST')
    expect(post.at(-1)?.[2]).toEqual({ url: 'https://ok.example.com/in', events: ['task.created', 'task.updated', 'task.completed'], project_id: null })
    expect(w.get('[data-testid="webhook-secret-value"]').text()).toContain('vtwh_3f9aXyZ••')
    expect(w.get('[data-testid="webhook-secret-value"]').text()).not.toContain('SECRETSECRET')
    await w.get('[data-testid="webhook-secret-eye"]').trigger('click')
    expect(w.get('[data-testid="webhook-secret-value"]').text()).toBe('vtwh_SECRETSECRETSECRET')
  })

  it('deletes at once with Undo, and puts the row back with an error toast when the server refuses', async () => {
    answer = (method) => (method === 'DELETE' ? new Response(JSON.stringify({ message: 'no' }), { status: 500 }) : null)
    const w = render()
    await flushPromises()
    const menu = w.vm as unknown as { $: { setupState: { remove: (e: WebhookEndpoint) => Promise<void>; endpoints: WebhookEndpoint[] } } }
    const removing = menu.$.setupState.remove(menu.$.setupState.endpoints[0])
    await w.vm.$nextTick()
    expect(w.find('[data-testid="webhook-row-01JE7K0000000000000000000A"]').exists()).toBe(false)
    await removing
    await flushPromises()
    expect(w.find('[data-testid="webhook-row-01JE7K0000000000000000000A"]').exists()).toBe(true)
    expect(useToast().toasts.some((x) => x.title === 'Could not change the endpoint.')).toBe(true)
  })

  it('shows the auto-disabled card and re-enables with If-Match', async () => {
    endpoints = [endpoint({ status: 'disabled', active: true, disabled_reason: 'failing', disabled_at: '2026-11-29T10:00:00Z', last_delivery: { status: 'failed', response_code: 503, attempts: 8, error_code: 'http_503', at: '2026-11-29T09:00:00Z' } })]
    answer = (method, url) => (method === 'PUT' && url.endsWith('/active') ? new Response(JSON.stringify({ data: endpoint() })) : null)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="webhook-row-01JE7K0000000000000000000A"] button').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="webhook-disabled"]').text()).toContain('failed for 3 days (last answer: 503)')
    await w.get('[data-testid="webhook-reenable"]').trigger('click')
    await flushPromises()
    const put = calls.find(([m]) => m === 'PUT')
    expect(put?.[2]).toEqual({ active: true })
    expect(w.get('[data-testid="webhook-status-01JE7K0000000000000000000A"]').text()).toBe('Active')
  })

  it('retries a delivery from the log, and rolls back with a toast on refusal', async () => {
    answer = (method, url) => (method === 'POST' && url.endsWith('/retry') ? new Response(JSON.stringify({ message: 'old', code: 'webhook_payload_expired' }), { status: 422 }) : null)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="webhook-row-01JE7K0000000000000000000A"] button').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="webhook-log"]').text()).toContain('3 / 8')
    await w.get('[data-testid="webhook-retry-01JD"]').trigger('click')
    await flushPromises()
    expect(useToast().toasts.some((x) => x.title === 'This delivery is older than 7 days and cannot be sent again.')).toBe(true)
    expect(w.get('[data-testid="webhook-log"]').text()).toContain('3 / 8')
  })

  it('queues a test ping: the log shows it at once, and drops it with an error toast when the server refuses', async () => {
    let refuse = false
    answer = (method, url) => (method === 'POST' && url.endsWith('/ping') ? (refuse ? new Response(JSON.stringify({ message: 'no' }), { status: 500 }) : new Response(JSON.stringify({ data: { id: '01JP', delivery_id: 'dlv_01JP', status: 'pending' } }), { status: 202 })) : null)
    const w = render()
    await flushPromises()
    const page = w.vm as unknown as { $: { setupState: { ping: (e: WebhookEndpoint) => Promise<void>; endpoints: WebhookEndpoint[] } } }
    await page.$.setupState.ping(page.$.setupState.endpoints[0])
    await flushPromises()
    expect(calls.some(([m, u]) => m === 'POST' && u.endsWith('/ping'))).toBe(true)
    expect(useToast().toasts.some((x) => x.title === 'Ping sent — check the delivery log')).toBe(true)

    refuse = true
    useToast().clear()
    const pinging = page.$.setupState.ping(page.$.setupState.endpoints[0])
    await w.vm.$nextTick()
    await w.vm.$nextTick()
    expect(w.get('[data-testid="webhook-log"]').text()).toContain('Queued')
    await pinging
    await flushPromises()
    expect(useToast().toasts.some((x) => x.title === 'Could not queue the test ping')).toBe(true)
  })
})
