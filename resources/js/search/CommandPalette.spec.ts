import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'

const visit = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => ({ ...(await original<typeof import('@inertiajs/vue3')>()), router: { visit: (...a: unknown[]) => visit(...a) } }))
const CommandPalette = (await import('./CommandPalette.vue')).default
enableAutoUnmount(afterEach)

const alpha = { id: 'W1', slug: 'alpha', name: 'Alpha' }
const beta = { id: 'W2', slug: 'beta', name: 'Beta' }
const answer = {
  tasks: [
    { id: 'T1', title: 'Send signed offer', workspace: alpha, project: { id: 'P1', name: 'Redrent', color: null }, due_on: '2026-12-02', completed: false },
    { id: 'T2', title: 'Offer for Beta', workspace: beta, project: null, due_on: null, completed: false },
  ],
  projects: [{ id: 'P2', name: 'Offers & proposals', color: null, tasks: 14, workspace: alpha }],
  people: [],
}
let respond: (url: string) => Promise<Response>

beforeEach(() => {
  vi.useFakeTimers()
  visit.mockReset()
  useToast().clear()
  respond = async () => new Response(JSON.stringify({ data: answer }), { status: 200 })
  vi.stubGlobal('fetch', vi.fn(async (url: string) => respond(url)))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

function render() {
  return mount(CommandPalette, {
    attachTo: document.body,
    props: { open: true, workspace: { ...alpha, role: 'owner' }, locale: 'en' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}
async function type(q: string) {
  const input = document.querySelector<HTMLInputElement>('.vt-cp__input')!
  input.value = q
  input.dispatchEvent(new Event('input'))
  await vi.advanceTimersByTimeAsync(150)
  await flushPromises()
}
const labels = () => [...document.querySelectorAll('.vt-cp__group-label')].map((x) => x.textContent)
const options = () => [...document.querySelectorAll('[role="option"]')].map((x) => x.textContent)

describe('⌘K (Figma 112:2417)', () => {
  it('shows this workspace first, then my other workspaces, then commands', async () => {
    render()
    await type('offer')
    expect(labels()).toEqual(['Tasks', 'Projects', 'In your other workspaces', 'Commands'])
    expect(options()[0]).toBe('Send signed offerRedrent · Dec 2')
    expect(options()[2]).toBe('Offer for BetaPrivate task · No dateBeta')
    expect(options()).toContain('Create task “offer”Q')
  })

  it('opens a task in its own workspace', async () => {
    render()
    await type('offer')
    ;(document.querySelectorAll<HTMLElement>('[role="option"]')[2]!).click()
    expect(visit).toHaveBeenCalledWith('/w/beta?task=T2')
  })

  it('never lets a late answer overwrite a newer one', async () => {
    let release: () => void = () => {}
    respond = (url) => url.includes('q=of&')
      ? new Promise((r) => (release = () => r(new Response(JSON.stringify({ data: { tasks: [], projects: [], people: [] } }), { status: 200 }))))
      : Promise.resolve(new Response(JSON.stringify({ data: answer }), { status: 200 }))
    render()
    await type('of')
    await type('offer')
    release()
    await flushPromises()
    expect(options()[0]).toBe('Send signed offerRedrent · Dec 2')
  })

  it('says so when search fails, instead of an empty list', async () => {
    respond = async () => new Response(JSON.stringify({ message: 'x' }), { status: 503 })
    render()
    await type('offer')
    expect(useToast().toasts.map((x) => x.title)).toContain('Search is not available right now. Try again in a moment.')
  })
})

describe('⌘K · Recently opened (M6.1 U2, Figma 137:18054)', () => {
  const recent = [
    { type: 'task', id: 'T9', title: 'Review homepage hero copy', completed: false, project: { id: 'P1', name: 'Website relaunch' }, opened_at: new Date(Date.now() - 120_000).toISOString() },
    { type: 'project', id: 'P3', title: 'NKA grant 2026', icon: null, color: null, opened_at: new Date(Date.now() - 3_600_000).toISOString() },
  ]

  it('shows what I opened last in this workspace, then the actions — and searches once I type', async () => {
    respond = async (url) => new Response(JSON.stringify({ data: url.includes('/recent') ? recent : answer }), { status: 200 })
    render()
    await flushPromises()
    expect(labels()).toEqual(['Recent', 'Actions'])
    expect(options()[0]).toContain('Review homepage hero copy')
    expect(options()[0]).toContain('Website relaunch · task ·')
    expect(options()[1]).toContain('project ·')
    expect(options()).toContain('Create task…Q')
    expect(options()).toContain('Keyboard shortcuts?')
    expect(vi.mocked(fetch).mock.calls.some(([url]) => String(url) === '/api/v1/w/alpha/recent?limit=10')).toBe(true)

    await type('offer')
    expect(labels()).not.toContain('Recent')
  })

  it('opens a recent task or project in this workspace', async () => {
    respond = async (url) => new Response(JSON.stringify({ data: url.includes('/recent') ? recent : answer }), { status: 200 })
    render()
    await flushPromises()
    document.querySelectorAll<HTMLElement>('[role="option"]')[1].click()
    await flushPromises()
    expect(visit).toHaveBeenCalledWith('/w/alpha/p/P3')
  })

  it('M7.2 (a): lists an opened doc as "Doc · project · when" and opens it in its project\'s Docs tab (Figma 167:26654)', async () => {
    const withDoc = [{ type: 'doc', id: 'D1', title: 'Launch brief', project: { id: 'P1', name: 'Website relaunch' }, opened_at: new Date(Date.now() - 7_200_000).toISOString() }, ...recent]
    respond = async (url) => new Response(JSON.stringify({ data: url.includes('/recent') ? withDoc : answer }), { status: 200 })
    render()
    await flushPromises()
    expect(options()[0]).toContain('Launch brief')
    expect(options()[0]).toContain('Doc · Website relaunch ·')
    document.querySelectorAll<HTMLElement>('[role="option"]')[0].click()
    await flushPromises()
    expect(visit).toHaveBeenCalledWith('/w/alpha/p/P1/docs?doc=D1')
  })

  it('still searches when the recent list cannot be read', async () => {
    respond = async (url) => (url.includes('/recent') ? new Response('{}', { status: 500 }) : new Response(JSON.stringify({ data: answer }), { status: 200 }))
    render()
    await flushPromises()
    expect(labels()).toEqual(['Actions'])
    await type('offer')
    expect(labels()).toContain('Tasks')
  })
})
