import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'

const visit = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => ({ ...(await original<typeof import('@inertiajs/vue3')>()), router: { visit: (...a: unknown[]) => visit(...a) } }))
const refs = await import('./taskRefs')
const RichTextView = (await import('./RichTextView.vue')).default
enableAutoUnmount(afterEach)

const WS = '01JWSAAAAAAAAAAAAAAAAAAAAA'
const T1 = '01JTASKAAAAAAAAAAAAAAAAAAA'
const T2 = '01JTASKBBBBBBBBBBBBBBBBBBB'
let calls: string[] = []

beforeEach(() => {
  calls = []
  visit.mockReset()
  refs.forgetCards()
  refs.setWorkspaces([{ id: WS, slug: 'alpha' }])
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(url)
    return new Response(JSON.stringify({ data: [
      { id: T1, restricted: false, title: 'Build blog template', completed: false, type: 'task', project_name: 'Website', section_name: 'In progress' },
      { id: T2, restricted: true },
    ] }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const view = (...ids: string[]) =>
  mount(RichTextView, {
    props: { doc: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'See ' }, ...ids.map((id) => ({ type: 'taskRef' as const, attrs: { id, workspace: WS } }))] }] } },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

describe('task links — M6.2 T9 (Figma 139:20343)', () => {
  it('draws a live chip for a visible task and "Restricted task" — with no title — for any other, in one request', async () => {
    const w = view(T1, T2)
    await flushPromises()
    await new Promise((r) => setTimeout(r, 0))
    await flushPromises()

    expect(calls).toHaveLength(1)
    expect(calls[0]).toContain('/api/v1/w/alpha/task-refs?')
    const chips = w.findAll('[data-testid="task-ref"]')
    expect(chips[0]!.attributes('data-state')).toBe('visible')
    expect(chips[0]!.text()).toContain('Build blog template')
    expect(chips[0]!.text()).toContain('In progress')
    expect(chips[0]!.attributes('href')).toBe(`/w/alpha?task=${T1}`)
    expect(chips[1]!.attributes('data-state')).toBe('restricted')
    expect(chips[1]!.text()).toBe('Restricted task')
    expect(chips[1]!.element.tagName).toBe('SPAN')
  })

  it('treats a link into a workspace I am not in as restricted without asking anyone', async () => {
    refs.setWorkspaces([])
    const w = view(T1)
    await flushPromises()
    expect(calls).toHaveLength(0)
    expect(w.find('[data-testid="task-ref"]').attributes('data-state')).toBe('restricted')
  })

  it('opens the panel on a plain click when the page has one, and leaves ⌘/middle clicks to the browser', () => {
    const opened: string[] = []
    const release = refs.onOpenTask(() => 'alpha', (id) => opened.push(id))
    const plain = new MouseEvent('click', { button: 0, cancelable: true })
    refs.followTaskLink(plain, 'alpha', T1)
    expect(plain.defaultPrevented).toBe(true)
    expect(opened).toEqual([T1])
    expect(visit).not.toHaveBeenCalled()

    const meta = new MouseEvent('click', { button: 0, metaKey: true, cancelable: true })
    refs.followTaskLink(meta, 'alpha', T1)
    expect(meta.defaultPrevented).toBe(false)

    release()
    refs.followTaskLink(new MouseEvent('click', { button: 0, cancelable: true }), 'alpha', T1)
    expect(visit).toHaveBeenCalledWith(`/w/alpha?task=${T1}`)
  })

  it('says so once when the links cannot be read, and shows them restricted rather than guessed', async () => {
    const failed = vi.fn()
    refs.onTaskRefFailure(failed)
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 500 })))
    const w = view(T1)
    await new Promise((r) => setTimeout(r, 0))
    await flushPromises()
    expect(failed).toHaveBeenCalledTimes(1)
    expect(w.find('[data-testid="task-ref"]').attributes('data-state')).toBe('restricted')
    refs.onTaskRefFailure(null)
  })
})
