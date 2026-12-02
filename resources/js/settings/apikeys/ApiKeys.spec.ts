import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import type { ApiKey } from './api'
import { expiresAt, expiresSoon, maxCustomDay, minCustomDay } from './expiry'

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { shell: null, preferences: { timezone: 'UTC', weekStart: 1 } } }),
    Head: vue.defineComponent({ setup: () => () => null }),
    Link: vue.defineComponent({
      props: { href: { type: String, required: true } },
      setup: (props, { slots, attrs }) => () => vue.h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
  }
})
vi.mock('@/layouts/AppShell.vue', () => ({ default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }) }))
const ApiKeys = (await import('@/pages/Settings/ApiKeys.vue')).default
enableAutoUnmount(afterEach)

/*
 * M7.6 — Workspace settings → API keys (Figma 167:26622 + dev notes 1–5): the list (prefix only,
 * scope badge, last used, expiry warning ≤ 7 days, dimmed expired / revoked rows), the create dialog
 * (inline errors, Idempotency-Key, a refusal keeps it open with a toast), the one-time reveal (Copy →
 * Copied, close without copying asks first, the secret leaves the DOM), revoke (no confirm: dims at once,
 * Undo for 10 s; a refusal jumps back with an error toast), empty and error states.
 */
const NOW = new Date('2026-12-02T10:00:00Z')
// A made-up key, assembled at run time (no key-shaped literal in the repository).
const SECRET = ['vtk', '003aUlTJC7tj', 'lCTQj2uNU3MF', 'agCXG9LRKRcw', 'GkBIDlf3gkEg4'].join('_').replace(/_(?!0)/g, '')
const key = (over: Partial<ApiKey> = {}): ApiKey => ({
  id: '01KEY0000000000000000000A1', name: 'Zapier sync', prefix: 'vtk_8fK2', scope: 'write', status: 'active',
  created_at: '2026-11-01T10:00:00Z', expires_at: '2027-03-02T10:00:00Z', last_used_at: '2026-12-02T09:57:00Z',
  revoked_at: null, revoked_by: null, owner: { sub: 'sub-ada', name: 'Ada' }, mine: true, can_revoke: true, ...over,
})
let list: ApiKey[]
let seesAll: boolean
let failWith: { create?: number; revoke?: number; list?: number }
let calls: { method: string; url: string; body: Record<string, unknown> | null; headers: Record<string, string> }[]

beforeEach(async () => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
  list = [
    key(),
    key({ id: '01KEY0000000000000000000A2', name: 'Reporting script', prefix: 'vtk_Qm7x', scope: 'read', expires_at: '2026-12-06T10:00:00Z', last_used_at: null }),
    key({ id: '01KEY0000000000000000000A3', name: 'Old CI token', prefix: 'vtk_a91B', status: 'expired', expires_at: '2026-11-30T10:00:00Z', can_revoke: false }),
    key({ id: '01KEY0000000000000000000A4', name: 'Laptop test', prefix: 'vtk_Zz03', status: 'revoked', revoked_at: '2026-11-28T10:00:00Z', revoked_by: { system: false, name: 'Tamás' }, can_revoke: false }),
  ]
  seesAll = false
  failWith = {}
  calls = []
  await loadNamespace('apikeys')
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push({ method, url, body: init.body ? JSON.parse(String(init.body)) : null, headers: (init.headers ?? {}) as Record<string, string> })
    const fail = method === 'GET' ? failWith.list : method === 'POST' ? failWith.create : failWith.revoke
    if (fail) return new Response(JSON.stringify({ message: 'no', errors: fail === 422 ? { name: ['bad'] } : {}, code: 'x' }), { status: fail })
    if (method === 'GET') return new Response(JSON.stringify({ data: list, can_see_all: seesAll }))
    if (method === 'POST') return new Response(JSON.stringify({ data: key({ id: '01KEY0000000000000000000B1', name: 'New one', prefix: SECRET.slice(0, 8), last_used_at: null }), token: SECRET }), { status: 201 })
    return new Response(JSON.stringify({ data: { ...list[0], status: 'revoked', can_revoke: false }, undo_token: 'undo-1', undo_expires_at: '2026-12-02T10:01:00Z' }))
  }))
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
  document.body.innerHTML = ''
})

const i18n = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
const member: WorkspaceItem = { id: 'A', slug: 'alpha', name: 'Alpha', role: 'member' }
const render = async (workspace: WorkspaceItem = member) => {
  const w = mount(ApiKeys, { attachTo: document.body, props: { workspace }, global: i18n })
  await flushPromises()
  return w
}
const q = <T extends HTMLElement = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const qa = (sel: string) => [...document.querySelectorAll<HTMLElement>(sel)]
const click = async (sel: string) => {
  q(sel)!.click()
  await flushPromises()
}

describe('expiry rules (dev note 2)', () => {
  it('turns a preset into now + N days and a custom day into its local end, never past 365 days', () => {
    expect(expiresAt(90, null, NOW)).toBe('2027-03-02T10:00:00.000Z')
    expect(expiresAt('custom', null, NOW)).toBeNull()
    expect(expiresAt('custom', '2026-12-01', NOW)).toBeNull()
    expect(expiresAt('custom', '2028-02-01', NOW)).toBeNull()
    expect(expiresAt('custom', maxCustomDay(NOW), NOW)).not.toBeNull()
    expect(new Date(expiresAt('custom', maxCustomDay(NOW), NOW)!).getTime()).toBeLessThanOrEqual(NOW.getTime() + 365 * 86_400_000)
    expect(expiresAt('custom', minCustomDay(NOW), NOW)).not.toBeNull()
  })

  it('warns within 7 days, not after expiry', () => {
    expect(expiresSoon('2026-12-06T10:00:00Z', NOW)).toBe(true)
    expect(expiresSoon('2026-12-12T10:00:00Z', NOW)).toBe(false)
    expect(expiresSoon('2026-12-01T10:00:00Z', NOW)).toBe(false)
  })
})

describe('the list (dev note 1)', () => {
  it('shows the prefix only, the scope, last use, the expiry warning, and dims expired and revoked keys', async () => {
    await render()
    const rows = qa('[data-testid="api-key-row"]')
    expect(rows).toHaveLength(4)
    expect(rows[0]!.textContent).toContain('vtk_8fK2…')
    expect(rows[0]!.textContent).toContain('Read & write')
    expect(rows[0]!.textContent).toContain('3 minutes ago')
    expect(rows[1]!.textContent).toContain('Never')
    expect(rows[1]!.querySelector('.ak__meta--warn')).not.toBeNull()
    expect(rows[2]!.dataset.status).toBe('expired')
    expect(rows[2]!.textContent).toContain('Expired')
    expect(rows[3]!.textContent).toContain('by Tamás')
    expect(rows.map((r) => r.querySelector('[data-testid="api-key-revoke"]') !== null)).toEqual([true, true, false, false])
    expect(document.body.textContent).not.toContain(SECRET)
  })

  it('shows owners and admins every key with whose it is', async () => {
    seesAll = true
    list = [key({ owner: { sub: 'sub-anna', name: 'Anna Kovács' }, mine: false })]
    await render({ ...member, role: 'admin' })
    expect(q('[data-testid="api-key-row"]')!.textContent).toContain('Anna Kovács · last used 3 minutes ago')
    expect(document.body.textContent).toContain('Owners and admins see and revoke every member’s key')
  })

  it('offers Create on the empty state, and Retry when the list cannot load', async () => {
    list = []
    await render()
    expect(q('[data-testid="api-keys-empty"]')!.textContent).toContain('No API keys yet')
    expect(q('[data-testid="api-key-new"]')).not.toBeNull()

    failWith.list = 500
    document.body.innerHTML = ''
    await render()
    expect(q('[data-testid="api-keys-error"]')).not.toBeNull()
    expect(useToast().toasts.map((x) => x.title)).toContain('Couldn’t load the API keys.')
  })
})

describe('create and the one-time reveal (dev notes 2–3)', () => {
  const fill = async (name: string) => {
    const input = q<HTMLInputElement>('[data-testid="api-key-name"] input, input[data-testid="api-key-name"]')!
    input.value = name
    input.dispatchEvent(new Event('input'))
    await flushPromises()
  }

  it('checks the name inline and sends nothing until it is valid', async () => {
    await render()
    await click('[data-testid="api-key-new"]')
    await click('[data-testid="api-key-submit"]')
    expect(q('[data-testid="api-key-create"]')!.textContent).toContain('Give the key a name (1–60 characters).')
    expect(calls.filter((c) => c.method === 'POST')).toHaveLength(0)
  })

  it('creates with an Idempotency-Key, reveals the key once, and asks before closing without copying', async () => {
    await render()
    await click('[data-testid="api-key-new"]')
    await fill('New one')
    await click('[data-testid="api-key-scope-read"]')
    await click('[data-testid="api-key-submit"]')
    const post = calls.find((c) => c.method === 'POST')!
    expect(post.url).toBe('/api/v1/w/alpha/api-tokens')
    expect(post.body).toMatchObject({ name: 'New one', scope: 'read', expires_at: '2027-03-02T10:00:00.000Z' })
    expect(post.headers['Idempotency-Key']).toBeTruthy()

    expect(q('[data-testid="api-key-secret"]')!.textContent).toBe(SECRET)
    expect(q('[data-testid="api-key-usage"]')!.textContent).toContain('Authorization: Bearer vtk_…')
    expect(q('[data-testid="api-key-usage"]')!.textContent).toContain('/api/v1/w/alpha/tasks')
    expect(q('[data-testid="api-key-usage"]')!.textContent).not.toContain(SECRET)
    await click('[data-testid="api-key-done"]')
    expect(q('[data-testid="api-key-close-confirm"]')!.textContent).toContain('You won’t see this key again — close anyway?')
    await click('[data-testid="api-key-close-back"]')
    expect(q('[data-testid="api-key-secret"]')).not.toBeNull()
    await click('[data-testid="api-key-done"]')
    await click('[data-testid="api-key-close-anyway"]')
    expect(document.body.textContent).not.toContain(SECRET)
    expect(qa('[data-testid="api-key-row"]')[0]!.textContent).toContain('New one')
  })

  it('flips Copy to Copied and then closes without asking', async () => {
    const writeText = vi.fn(async () => undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    await render()
    await click('[data-testid="api-key-new"]')
    await fill('New one')
    await click('[data-testid="api-key-submit"]')
    await click('[data-testid="api-key-copy"]')
    expect(writeText).toHaveBeenCalledWith(SECRET)
    expect(q('[data-testid="api-key-copy"]')!.textContent).toContain('Copied')
    await click('[data-testid="api-key-done"]')
    expect(q('[data-testid="api-key-reveal"]')).toBeNull()
    expect(q('[data-testid="api-key-close-confirm"]')).toBeNull()
  })

  it('keeps the dialog open with a danger toast and Retry when creating fails (nothing saved)', async () => {
    failWith.create = 500
    await render()
    await click('[data-testid="api-key-new"]')
    await fill('New one')
    await click('[data-testid="api-key-submit"]')
    const toast = useToast().toasts.find((x) => x.title === 'Couldn’t create the key')
    expect(toast?.description).toBe('Nothing was saved. Try again.')
    expect(toast?.action?.label).toBe('Retry')
    expect(q('[data-testid="api-key-create"]')).not.toBeNull()
    expect(q('[data-testid="api-key-secret"]')).toBeNull()
  })
})

describe('revoke (dev note 4)', () => {
  it('revokes at once — no confirm dialog (rule 4) — dims the row and offers Undo for 10 seconds', async () => {
    await render()
    await click('[data-testid="api-key-revoke"]')
    expect(q('[role="dialog"]')).toBeNull()
    expect(calls.find((c) => c.method === 'DELETE')!.url).toBe('/api/v1/w/alpha/api-tokens/01KEY0000000000000000000A1')
    expect(qa('[data-testid="api-key-row"]')[0]!.dataset.status).toBe('revoked')
    const toast = useToast().toasts.find((x) => x.title === 'Key revoked')
    expect(toast?.description).toBe('“Zapier sync” no longer works.')
    expect(toast?.duration).toBe(10_000)
    expect(toast?.action?.label).toBe('Undo')
  })

  it('jumps back with an error toast when the server refuses', async () => {
    failWith.revoke = 500
    await render()
    await click('[data-testid="api-key-revoke"]')
    expect(qa('[data-testid="api-key-row"]')[0]!.dataset.status).toBe('active')
    expect(useToast().toasts.map((x) => x.title)).toContain('Couldn’t revoke the key.')
  })
})
