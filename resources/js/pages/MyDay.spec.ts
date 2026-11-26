import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { shell: { user: { sub: 'me', name: 'Ada Lovelace' }, workspaces: [], projects: [] }, preferences: { weekStart: 1, timezone: 'UTC' } } }),
    router: { post: vi.fn(), visit: vi.fn() },
    Head: vue.defineComponent({ render: () => null }),
    Link: vue.defineComponent({ props: { href: { type: String, required: true } }, setup: (p, { slots }) => () => vue.h('a', { href: p.href }, slots.default?.()) }),
  }
})
const MyDay = (await import('./MyDay.vue')).default
enableAutoUnmount(afterEach)

const item = (id: string, over: Record<string, unknown> = {}) => ({
  id, title: `Task ${id}`, assignee_sub: 'me', priority: 'none', start_on: null, due_on: null, due_at: null, completed: false, completed_at: null,
  version: 1, created_at: null, position: 'V', workspace: { id: 'W1', slug: 'alpha', name: 'Alpha' }, project: null, due_date: null, my_day: null, ...over,
})
let workspaces = [{ id: 'W1', slug: 'alpha', name: 'Alpha' }]
let calls: [string, string][] = []
let failPatch = false
let failWrite = false
let bodies: [string, unknown][] = []

beforeEach(() => {
  workspaces = [{ id: 'W1', slug: 'alpha', name: 'Alpha' }]
  calls = []
  failPatch = false
  failWrite = false
  bodies = []
  useToast().clear()
  localStorage.clear()
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url])
    if (init.body) bodies.push([url, JSON.parse(String(init.body))])
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (failWrite && init.method !== 'GET' && init.method !== undefined && !url.includes('/quick-add/parse')) return json({ message: 'x' }, 500)
    if (url.startsWith('/api/v1/me/day') && (init.method ?? 'GET') === 'GET') {
      return json({
        today: '2026-11-26',
        blocks: {
          overdue: [item('late', { due_on: '2026-11-24', due_date: '2026-11-24' })],
          today: [item('carried', { my_day: { date: '2026-11-25', carried: true, position: 'V' } }), item('due', { due_on: '2026-11-26', due_date: '2026-11-26' })],
          done: [item('done', { completed: true })],
          next: [item('soon', { due_on: '2026-11-30', due_date: '2026-11-30', day: '2026-11-30' })],
          later: [],
        },
        summary: { done: 1, total: 3 },
        workspaces,
      })
    }
    if (url.endsWith('/members')) return json({ data: [] })
    if (url.includes('/quick-add/parse')) return json({ data: { title: '', tokens: [] } })
    if (init.method === 'PATCH') return failPatch ? json({ message: 'x' }, 500) : json({ data: item('due', { completed: true, version: 2 }) })
    if (init.method === 'DELETE') return json({ data: { date: null }, undo_token: 'tok' })
    return json({ data: { date: '2026-11-26' } })
  }))
})
afterEach(() => vi.unstubAllGlobals())

function render() {
  return mount(MyDay, {
    attachTo: document.body,
    props: { workspace: { id: 'W1', slug: 'alpha', name: 'Alpha', role: 'member' } },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}
const titles = (w: ReturnType<typeof render>, block: string) => w.findAll(`[data-block="${block}"] .row__title`).map((r) => r.text())

describe('My Day page (Figma 112:736)', () => {
  it('shows the blocks in order — Overdue, Today (with done), Next 7 days collapsed, Later collapsed', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('.block__name').map((b) => b.text())).toEqual(['Overdue', 'Today', 'Next 7 days', 'Later & no date'])
    expect(titles(w, 'today')).toEqual(['Task carried', 'Task due', 'Task done'])
    expect(titles(w, 'next')).toEqual([])
    expect(w.get('[data-block="next"] .block__hint').text()).toContain('1')
    expect(w.get('.day__summary').text()).toBe('1 of 3 tasks done today · 1 overdue')
    expect(w.get('.day__ratio').text()).toBe('1 / 3')
  })

  it('marks a task carried over from yesterday', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('[data-block="today"] .row')[0]!.text()).toContain('From yesterday')
  })

  it('hides the workspace filter and tags with one membership, shows them with several', async () => {
    const one = render()
    await flushPromises()
    expect(one.find('.tag:not(.tag--carried)').exists()).toBe(false)
    expect(one.find('.day__head .tool').exists()).toBe(false)

    workspaces = [{ id: 'W1', slug: 'alpha', name: 'Alpha' }, { id: 'W2', slug: 'bravo', name: 'Bravo' }]
    const many = render()
    await flushPromises()
    expect(many.findAll('.tag:not(.tag--carried)').length).toBeGreaterThan(0)
    expect(many.get('.day__head .tool').text()).toBe('All workspaces')
  })

  it('plans an overdue task for today with one click, without touching its due date', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-block="overdue"] .icon').trigger('click')
    await flushPromises()
    expect(calls).toContainEqual(['PUT', '/api/v1/w/alpha/tasks/late/my-day'])
    expect(calls.some(([m, u]) => m === 'PATCH' && u.includes('/late'))).toBe(false)
  })

  it('ticks a task at once and puts it back with an error toast when the server refuses', async () => {
    failPatch = true
    const w = render()
    await flushPromises()
    const check = w.findAll('[data-block="today"] .check')[1]!
    await check.trigger('click')
    expect(check.attributes('aria-checked')).toBe('true')
    await flushPromises()
    expect(w.findAll('[data-block="today"] .check')[1]!.attributes('aria-checked')).toBe('false')
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('⌘↓ sends the whole open Today list in the new order (planned and due-today alike)', async () => {
    const w = render()
    await flushPromises()
    await w.findAll('[data-block="today"] .row')[0]!.trigger('keydown', { key: 'ArrowDown', metaKey: true })
    expect(titles(w, 'today').slice(0, 2)).toEqual(['Task due', 'Task carried'])
    await flushPromises()
    expect(bodies).toContainEqual(['/api/v1/me/day/order', { task_ids: ['due', 'carried'] }])
  })

  it('shows a reorder at once and puts it back with an error toast when the server refuses', async () => {
    failWrite = true
    const w = render()
    await flushPromises()
    await w.findAll('[data-block="today"] .row')[0]!.trigger('keydown', { key: 'ArrowDown', metaKey: true })
    expect(titles(w, 'today').slice(0, 2)).toEqual(['Task due', 'Task carried'])
    await flushPromises()
    expect(titles(w, 'today').slice(0, 2)).toEqual(['Task carried', 'Task due'])
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('moves "Do today" into Today at once, and back on failure', async () => {
    failWrite = true
    const w = render()
    await flushPromises()
    await w.get('[data-block="overdue"] .icon').trigger('click')
    expect(titles(w, 'today')).toContain('Task late')
    await flushPromises()
    expect(titles(w, 'overdue')).toEqual(['Task late'])
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('removes a planned task from Today at once and offers Undo', async () => {
    const w = render()
    await flushPromises()
    await w.findAll('[data-block="today"] .icon')[0]!.trigger('click')
    expect(titles(w, 'today')).not.toContain('Task carried')
    await flushPromises()
    expect(calls).toContainEqual(['DELETE', '/api/v1/w/alpha/tasks/carried/my-day'])
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: '“Task carried” removed from Today' })
  })

  it('does nothing when a row is dropped outside Today', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-block="next"] .block__toggle').trigger('click')
    await w.get('[data-block="overdue"] .row').trigger('dragstart')
    await w.get('[data-block="next"] .row').trigger('drop')
    await w.get('[data-block="next"]').trigger('drop')
    await flushPromises()
    expect(calls.filter(([m]) => m === 'PUT')).toEqual([])
  })

  it('remembers which blocks are open', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-block="next"] .block__toggle').trigger('click')
    expect(titles(w, 'next')).toEqual(['Task soon'])
    expect(JSON.parse(localStorage.getItem('vt-myday-collapsed') ?? '[]')).toEqual(['later'])
  })
})
