import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { shell: { user: { sub: 'me', name: 'Me' }, workspaces: [], projects: [], unread: { W1: 2 } }, preferences: { weekStart: 1, timezone: 'UTC' } } }),
    router: { post: vi.fn(), visit: vi.fn() },
    Head: vue.defineComponent({ render: () => null }),
    Link: vue.defineComponent({ props: { href: { type: String, required: true } }, setup: (p, { slots }) => () => vue.h('a', { href: p.href }, slots.default?.()) }),
  }
})
const Inbox = (await import('./Inbox.vue')).default
enableAutoUnmount(afterEach)

const line = (id: string, over: object = {}) => ({
  id, kind: 'assigned', workspace: { id: 'W1', slug: 'alpha', name: 'Alpha' }, task: { id: 'T1', title: 'Hero copy', completed: false },
  actor: { sub: 'anna', name: 'Anna' }, excerpt: null, due_on: null, due_at: null, read: false, archived: false, created_at: new Date().toISOString(), ...over,
})
let fail = false
let calls: [string, string][] = []

beforeEach(() => {
  fail = false
  calls = []
  useToast().clear()
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url])
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (fail && init.method === 'POST') return json({ message: 'x' }, 500)
    if (url.startsWith('/api/v1/me/inbox?')) return json({ items: [line('N1'), line('N2', { kind: 'mentioned', excerpt: 'Can you check?' })], unread: 2, next_cursor: null, workspaces: [{ id: 'W1', slug: 'alpha', name: 'Alpha' }] })
    return json({ data: {} })
  }))
})
afterEach(() => vi.unstubAllGlobals())

function render() {
  return mount(Inbox, {
    attachTo: document.body,
    props: { workspace: { id: 'W1', slug: 'alpha', name: 'Alpha', role: 'owner' } },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

describe('Inbox (Figma 112:2959)', () => {
  it('reads as sentences, with the workspace and an excerpt', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('.line__text').map((x) => x.text())).toEqual(['Anna assigned you Hero copy', 'Anna mentioned you in Hero copy'])
    expect(w.find('.line__excerpt').text()).toBe('“Can you check?”')
    expect(w.find('.tag').text()).toBe('Alpha')
    expect(w.find('.ib__scope').text()).toBe('All workspaces · 2 unread')
  })

  it('takes "done" at once, and puts it back with an error toast when refused', async () => {
    fail = true
    const w = render()
    await flushPromises()
    await w.find('[aria-label="Done with “Hero copy”"]').trigger('click')
    expect(w.findAll('.line')).toHaveLength(1)
    await flushPromises()
    expect(w.findAll('.line')).toHaveLength(2)
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('marks everything read in one go', async () => {
    const w = render()
    await flushPromises()
    await w.find('.ib__tools button.vt-btn').trigger('click')
    expect(w.findAll('.line.is-unread')).toHaveLength(0)
    await flushPromises()
    expect(calls).toContainEqual(['POST', '/api/v1/me/inbox/read-all'])
  })
})
